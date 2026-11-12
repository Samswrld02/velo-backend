<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/__trust-proxy-check', function (Request $request) {
        return response()->json([
            'scheme' => $request->getScheme(),
            'secure' => $request->secure(),
            'host' => $request->getHost(),
        ]);
    });
});

test('honours x-forwarded-proto https from a trusted proxy', function () {
    $response = $this->withHeaders([
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'velo.nict.works',
        'X-Forwarded-For' => '1.2.3.4',
    ])->getJson('/__trust-proxy-check');

    $response->assertOk()
        ->assertJson([
            'scheme' => 'https',
            'secure' => true,
            'host' => 'velo.nict.works',
        ]);
});
