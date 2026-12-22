<?php

namespace App\Services;

use GuzzleHttp\Psr7\Utils;
use App\Models\ImageryData;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class GeoServerService
{
    private const PROCESSED_STYLE_NAME = 'pri_model_score';

    protected string $restUrl;
    protected string $username;
    protected string $password;
    protected string $workspace;
    protected string $wmsUrl;
    protected string $defaultSrs;

    public function __construct()
    {
        $config = config('geoserver');
        $this->restUrl = rtrim($config['url'] ?? '', '/');
        $this->username = $config['username'] ?? '';
        $this->password = $config['password'] ?? '';
        $this->workspace = $config['workspace'] ?? 'default';
        $this->defaultSrs = $config['default_srs'] ?? 'EPSG:4326';

        $configuredWms = $config['wms_url'] ?? '';
        if ($configuredWms) {
            $this->wmsUrl = rtrim($configuredWms, '/');
        } elseif ($this->restUrl !== '') {
            $this->wmsUrl = rtrim(preg_replace('#/rest$#', '/wms', $this->restUrl), '/');
        } else {
            $this->wmsUrl = '';
        }
    }

    public function getWorkspace(): string
    {
        return $this->workspace;
    }

    public function getWmsUrl(): string
    {
        return $this->wmsUrl;
    }

    public function buildIdentifier(string $imageryId, string $suffix): string
    {
        $normalised = Str::of($imageryId)->replace('-', '_')->slug('_');
        return trim("imagery_{$normalised}_{$suffix}", '_');
    }

    public function publishImageryLayer(ImageryData $imagery, string $filePath, string $variant = 'source'): ?array
    {
        if (!is_file($filePath)) {
            Log::warning('GeoServerService: File does not exist for publishing.', [
                'imagery_id' => $imagery->id,
                'path' => $filePath,
            ]);
            return null;
        }

        $suffix = $variant === 'processed' ? 'processed' : 'source';
        $storeName = $this->buildIdentifier($imagery->id, $suffix . '_store');
        $layerName = $this->buildIdentifier($imagery->id, $suffix . '_layer');

        if (!$this->restUrl || !$this->workspace) {
            Log::warning('GeoServerService: Missing REST endpoint or workspace configuration.');
            return null;
        }

        $workspaceEndpoint = sprintf('%s/workspaces/%s', $this->restUrl, $this->workspace);
        if (!$this->client()->get($workspaceEndpoint . '.json')->successful()) {
            Log::error('GeoServerService: Configured workspace was not found.', ['workspace' => $this->workspace]);
            return null;
        }

        $this->deleteLayer($layerName);
        $this->deleteCoverageStore($storeName);

        $storeEndpoint = $workspaceEndpoint . '/coveragestores';
        $storeResponse = $this->client()->post($storeEndpoint, [
            'coverageStore' => [
                'name' => $storeName,
                'workspace' => ['name' => $this->workspace],
                'type' => 'GeoTIFF',
                'enabled' => true,
                'url' => 'file:' . str_replace('\\', '/', $filePath),
            ],
        ]);

        if (!$storeResponse->successful()) {
            Log::error('GeoServerService: Unable to create coverage store in configured workspace.', [
                'workspace' => $this->workspace,
                'store' => $storeName,
                'status' => $storeResponse->status(),
                'body' => $storeResponse->body(),
            ]);
            return null;
        }

        $endpoint = sprintf(
            '%s/workspaces/%s/coveragestores/%s/external.geotiff',
            $this->restUrl,
            $this->workspace,
            $storeName
        );

        $query = http_build_query([
            'configure' => 'all',
            'coverageName' => $layerName,
        ]);

        $response = $this->client()
            ->withHeaders(['Content-Type' => 'text/plain'])
            ->send('PUT', $endpoint . '?' . $query, ['body' => $filePath]);


        if ($response->failed()) {
            Log::error('GeoServerService: Failed to publish GeoTIFF to GeoServer.', [
                'imagery_id' => $imagery->id,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        }

        $qualifiedName = $this->workspace . ':' . $layerName;

        $coverageResponse = $this->client()->put(
            sprintf(
                '%s/workspaces/%s/coveragestores/%s/coverages/%s',
                $this->restUrl,
                $this->workspace,
                $storeName,
                $layerName
            ),
            [
                'coverage' => [
                    'srs' => $this->defaultSrs,
                    'requestSRS' => ['string' => [$this->defaultSrs]],
                    'responseSRS' => ['string' => [$this->defaultSrs]],
                    'projectionPolicy' => 'REPROJECT_TO_DECLARED',
                    'enabled' => true,
                ],
            ]
        );

        if ($coverageResponse->failed()) {
            Log::warning('GeoServerService: Unable to configure coverage SRS.', [
                'imagery_id' => $imagery->id,
                'status' => $coverageResponse->status(),
                'body' => $coverageResponse->body(),
            ]);
        }

        $layerResponse = $this->client()->put(
            sprintf('%s/layers/%s', $this->restUrl, $qualifiedName),
            [
                'layer' => [
                    'enabled' => true,
                    'advertised' => true,
                    'type' => 'RASTER',
                    'projectionPolicy' => 'REPROJECT_TO_DECLARED',
                    'srs' => $this->defaultSrs,
                ],
            ]
        );

        if ($layerResponse->failed()) {
            Log::warning('GeoServerService: Unable to enable published layer.', [
                'imagery_id' => $imagery->id,
                'status' => $layerResponse->status(),
                'body' => $layerResponse->body(),
            ]);
        }

        $publishedStore = $this->client()->get($storeEndpoint . '/' . $storeName . '.json');
        $publishedLayer = $this->client()->get(sprintf('%s/layers/%s.json', $this->restUrl, $qualifiedName));
        if (!$publishedStore->successful() || $publishedStore->json('coverageStore.workspace.name') !== $this->workspace || !$publishedLayer->successful()) {
            Log::error('GeoServerService: Publication was not found in configured workspace.', [
                'workspace' => $this->workspace,
                'store' => $storeName,
                'layer' => $layerName,
            ]);
            return null;
        }

        if ($variant === 'processed') {
            try {
                $this->applyProcessedStyle($layerName);
            } catch (\Throwable $exception) {
                Log::warning('GeoServerService: Unable to apply prediction symbology.', [
                    'layer' => $qualifiedName,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $bounds = $this->fetchCoverageBounds($storeName, $layerName);

        return [
            'store' => $storeName,
            'layer' => $layerName,
            'qualified' => $qualifiedName,
            'wms_url' => $this->wmsUrl,
            'bounds' => $bounds,
        ];
    }

    public function applyProcessedStyle(string $layerName): string
    {
        $styleName = self::PROCESSED_STYLE_NAME;
        $stylesEndpoint = sprintf('%s/workspaces/%s/styles', $this->restUrl, $this->workspace);
        $styleEndpoint = $stylesEndpoint . '/' . $styleName;
        $existing = $this->client()->get($styleEndpoint . '.json');

        if ($existing->status() === 404) {
            $created = $this->client()
                ->withBody($this->predictionStyleSld(), 'application/vnd.ogc.sld+xml')
                ->post($stylesEndpoint . '?name=' . rawurlencode($styleName));

            // Another processing job may have created the shared style concurrently.
            if (!$created->successful() && !$this->client()->get($styleEndpoint . '.json')->successful()) {
                $created->throw();
            }
        } elseif (!$existing->successful()) {
            $existing->throw();
        }

        $qualifiedLayer = $this->workspace . ':' . $layerName;
        $qualifiedStyle = $this->workspace . ':' . $styleName;
        $layerEndpoint = sprintf('%s/layers/%s', $this->restUrl, $qualifiedLayer);
        $this->client()->put($layerEndpoint, [
            'layer' => ['defaultStyle' => ['name' => $qualifiedStyle]],
        ])->throw();
        $layer = $this->client()->get($layerEndpoint . '.json')->throw()->json('layer.defaultStyle');
        if (!in_array($layer['name'] ?? null, [$styleName, $qualifiedStyle], true)) {
            throw new \RuntimeException('GeoServer did not assign the prediction style.');
        }

        return $qualifiedStyle;
    }

    public function getProcessedStyle(string $layerName): ?array
    {
        $qualifiedLayer = $this->workspace . ':' . $layerName;
        $expected = self::PROCESSED_STYLE_NAME;
        $response = $this->client()->get(sprintf('%s/layers/%s.json', $this->restUrl, $qualifiedLayer));
        $name = $response->json('layer.defaultStyle.name');

        $qualifiedStyle = $this->workspace . ':' . $expected;
        if (!$response->successful() || !in_array($name, [$expected, $qualifiedStyle], true)) {
            return null;
        }

        $styleUrl = sprintf('%s/workspaces/%s/styles/%s.sld', $this->restUrl, $this->workspace, $expected);
        $sld = $this->client()->get($styleUrl)->throw()->body();
        $xml = simplexml_load_string($sld, \SimpleXMLElement::class, LIBXML_NONET);
        $entries = $xml ? $xml->xpath('//*[local-name()="ColorMapEntry"]') : [];
        $legend = [];
        foreach ($entries ?: [] as $entry) {
            $quantity = (string) $entry['quantity'];
            if (is_numeric($quantity)) {
                $legend[] = [
                    'value' => (float) $quantity,
                    'color' => (string) $entry['color'],
                    'label' => (string) $entry['label'],
                ];
            }
        }

        return ['name' => $qualifiedStyle, 'legend' => $legend];
    }

    protected function predictionStyleSld(): string
    {
        $styleName = self::PROCESSED_STYLE_NAME;
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <StyledLayerDescriptor version="1.0.0" xmlns="http://www.opengis.net/sld">
          <NamedLayer><Name>{$styleName}</Name><UserStyle><Title>Model score</Title>
            <FeatureTypeStyle><Rule><RasterSymbolizer>
              <ColorMap type="ramp">
                <ColorMapEntry color="#440154" quantity="0" label="Very low"/>
                <ColorMapEntry color="#3B528B" quantity="100" label="Low"/>
                <ColorMapEntry color="#21918C" quantity="1000" label="Moderate"/>
                <ColorMapEntry color="#5EC962" quantity="10000" label="High"/>
                <ColorMapEntry color="#FDE725" quantity="100000" label="Very high"/>
              </ColorMap>
            </RasterSymbolizer></Rule></FeatureTypeStyle>
          </UserStyle></NamedLayer>
        </StyledLayerDescriptor>
        XML;
    }

    public function removeImageryPublication(?string $layerName, ?string $storeName): void
    {
        if (!$layerName && !$storeName) {
            return;
        }

        try {
            if ($storeName) {
                // Release raster readers before removing the store and its backing file.
                $url = sprintf('%s/workspaces/%s/coveragestores/%s/reset', $this->restUrl, $this->workspace, $storeName);
                $response = $this->client()->post($url);
                if (!$response->successful() && !in_array($response->status(), [404, 405], true)) {
                    $response->throw();
                }
            }

            if ($layerName) {
                $this->deleteLayer($layerName);
            }

            if ($storeName) {
                $this->deleteCoverageStore($storeName);
            }

        } catch (\Throwable $exception) {
            Log::warning('GeoServerService: Failed to remove imagery publication.', [
                'layer' => $layerName,
                'store' => $storeName,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        }
    }

    public function resetResourceCache(): void
    {
        $this->client()->post($this->restUrl . '/reset')->throw();
    }

    public function getCoverageBounds(?string $storeName, ?string $layerName): ?array
    {
        if (!$storeName || !$layerName) {
            return null;
        }

        return $this->fetchCoverageBounds($storeName, $layerName);
    }

    protected function deleteLayer(string $layerName): void
    {
        if (!$layerName || !$this->restUrl) {
            return;
        }

        $qualified = $this->workspace . ':' . $layerName;
        $url = sprintf('%s/layers/%s', $this->restUrl, $qualified);
        $this->deletePublicationResource($url);
    }

    protected function deleteCoverageStore(string $storeName): void
    {
        if (!$storeName || !$this->restUrl || !$this->workspace) {
            return;
        }

        $url = sprintf(
            '%s/workspaces/%s/coveragestores/%s',
            $this->restUrl,
            $this->workspace,
            $storeName
        );

        $this->deletePublicationResource($url, '&purge=none');
    }

    protected function deletePublicationResource(string $url, string $additionalQuery = ''): void
    {
        $response = $this->client()->delete($url . '?recurse=true' . $additionalQuery);
        if ($response->status() !== 404) {
            $response->throw();
        }

        if ($this->client()->get($url . '.json')->status() !== 404) {
            throw new \RuntimeException('GeoServer resource could not be confirmed as deleted.');
        }
    }

    protected function client()
    {
        return Http::withOptions([
            'http_errors' => false,
            'timeout' => 60,
        ])->withBasicAuth($this->username, $this->password);
    }

    protected function fetchCoverageBounds(string $storeName, string $layerName): ?array
    {
        if (!$this->restUrl || !$this->workspace) {
            return null;
        }

        $url = sprintf(
            '%s/workspaces/%s/coveragestores/%s/coverages/%s.json',
            $this->restUrl,
            $this->workspace,
            $storeName,
            $layerName
        );

        $response = $this->client()->get($url);

        if ($response->failed()) {
            Log::debug('GeoServerService: Failed to fetch coverage bounds.', [
                'store' => $storeName,
                'layer' => $layerName,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $coverage = $response->json('coverage');
        if (!is_array($coverage)) {
            return null;
        }

        $native = $this->normaliseBoundingBox(
            $coverage['nativeBoundingBox'] ?? null,
            $coverage['srs'] ?? null
        );

        $wgs84 = $this->normaliseBoundingBox(
            $coverage['latLonBoundingBox'] ?? null,
            'EPSG:4326'
        );

        if (!$native && !$wgs84) {
            return null;
        }

        return array_filter([
            'native' => $native,
            'wgs84' => $wgs84,
        ]);
    }

    protected function normaliseBoundingBox($boundingBox, ?string $fallbackCrs = null): ?array
    {
        if (!is_array($boundingBox)) {
            return null;
        }

        $minx = $this->toFloat($boundingBox['minx'] ?? $boundingBox['west'] ?? null);
        $miny = $this->toFloat($boundingBox['miny'] ?? $boundingBox['south'] ?? null);
        $maxx = $this->toFloat($boundingBox['maxx'] ?? $boundingBox['east'] ?? null);
        $maxy = $this->toFloat($boundingBox['maxy'] ?? $boundingBox['north'] ?? null);

        if ($minx === null || $miny === null || $maxx === null || $maxy === null) {
            return null;
        }

        $projection = $boundingBox['crs'] ?? $boundingBox['srs'] ?? $fallbackCrs;

        return [
            'extent' => [$minx, $miny, $maxx, $maxy],
            'crs' => $projection,
            'projection' => $projection,
        ];
    }

    protected function toFloat($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        $filtered = filter_var($value, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION | FILTER_FLAG_ALLOW_SCIENTIFIC);

        return is_numeric($filtered) ? (float) $filtered : null;
    }
}
