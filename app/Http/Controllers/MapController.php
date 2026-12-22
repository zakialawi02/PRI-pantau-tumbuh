<?php

namespace App\Http\Controllers;

use App\Models\FieldArea;
use App\Models\ImageryData;
use App\Services\CopernicusTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Telescope;

class MapController extends Controller
{
    public function index()
    {
        $imagery = null;
        $fieldAreas = collect();

        if (Auth::check()) {
            $userId = Auth::id();

            $imagery = ImageryData::with('user')
                ->where('user_id', $userId)
                ->get();

            $fieldAreas = FieldArea::query()
                ->where('user_id', $userId)
                ->latest()
                ->get(['id', 'name', 'area_ha', 'geom']);
        }
        return view('pages.front.appMap', [
            'imagery' => $imagery,
            'fieldAreas' => $fieldAreas,
        ]);
    }

    public function downloadSentinelScene(Request $request, string $product)
    {
        $token = CopernicusTokenService::getDownloadAccessToken();
        abort_unless($token, 503, 'Copernicus download account authentication is unavailable.');

        $url = 'https://download.dataspace.copernicus.eu/odata/v1/Products(' . $product . ')/$value';

        try {
            $upstream = Telescope::withoutRecording(fn () => Http::withToken($token)
                ->connectTimeout(15)
                ->timeout(600)
                ->withOptions(['stream' => true])
                ->get($url));
        } catch (ConnectionException $exception) {
            abort(502, 'Unable to connect to the Copernicus download service.');
        }

        $body = $upstream->toPsrResponse()->getBody();
        if (!$upstream->successful()) {
            $body->close();
            abort(502, 'Copernicus could not download this product (HTTP ' . $upstream->status() . ').');
        }

        $filename = $request->query('filename');
        if (!is_string($filename) || !preg_match('/^[a-zA-Z0-9_.-]{1,120}\.zip$/i', $filename)) {
            $filename = $product . '.zip';
        }

        return response()->streamDownload(function () use ($body) {
            try {
                while (!$body->eof()) {
                    echo $body->read(1024 * 1024);
                    flush();
                }
            } finally {
                $body->close();
            }
        }, $filename, ['Content-Type' => 'application/zip']);
    }
}
