<?php

use App\Http\Controllers\MapController;
use App\Services\CopernicusTokenService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

it('requests a separate OData token using the Copernicus account username and password', function () {
    config([
        'services.copernicus.username' => 'test-account',
        'services.copernicus.password' => 'test-password',
        'services.copernicus.client_id' => 'sh-test-client',
        'services.copernicus.client_secret' => 'test-secret',
    ]);

    Http::fake(function (HttpRequest $request) {
        $token = $request['grant_type'] === 'password' ? 'odata-token' : 'sentinel-hub-token';

        return Http::response(['access_token' => $token, 'expires_in' => 600]);
    });

    expect(CopernicusTokenService::getDownloadAccessToken())->toBe('odata-token')
        ->and(CopernicusTokenService::getAccessToken())->toBe('sentinel-hub-token')
        ->and(CopernicusTokenService::getDownloadAccessToken())->toBe('odata-token');

    Http::assertSent(function (HttpRequest $request) {
        return $request['grant_type'] === 'password'
            && $request['client_id'] === 'cdse-public'
            && $request['username'] === 'test-account'
            && $request['password'] === 'test-password';
    });
    Http::assertSentCount(2);
});

it('streams a Sentinel product using the OData token in the authorization header', function () {
    config([
        'services.copernicus.username' => 'test-account',
        'services.copernicus.password' => 'test-password',
    ]);

    Http::fake([
        config('services.copernicus.token_endpoint') => Http::response(['access_token' => 'odata-token', 'expires_in' => 600]),
        'https://download.dataspace.copernicus.eu/*' => Http::response('sample archive', 200),
    ]);

    $product = '195827af-cb09-4824-8afb-fa795ce8077a';
    $request = Request::create('/dashboard/sentinel/download/' . $product, 'GET', ['filename' => 'scene.zip']);
    $response = (new MapController())->downloadSentinelScene($request, $product);

    expect($response->headers->get('content-type'))->toBe('application/zip')
        ->and($response->headers->get('content-disposition'))->toContain('scene.zip');

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://download.dataspace.copernicus.eu/odata/v1/Products(' . $product . ')/$value'
        && $request->hasHeader('Authorization', 'Bearer odata-token'));

    ob_start();
    $response->sendContent();
    expect(ob_get_clean())->toBe('sample archive');
});
