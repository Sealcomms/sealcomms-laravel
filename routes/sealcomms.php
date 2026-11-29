<?php

use Illuminate\Support\Facades\Route;
use Sealcomms\Laravel\Http\Controllers\EndpointController;

$mount = \Sealcomms\Laravel\Support\ConfigFactory::mount((array) config('sealcomms', []));
$mount = trim($mount, '/') === '' ? '' : '/' . trim($mount, '/');
$endpoints = array_merge([
    'details' => '/sealcomms/details',
    'handshake' => '/sealcomms/handshake',
    'client_incidents' => '/sealcomms/client-incidents',
    'incidents' => '/sealcomms/incidents',
], (array) config('sealcomms.endpoints', []));
$middleware = array_merge((array) config('sealcomms.routes.middleware', []), ['sealcomms']);

Route::middleware($middleware)->group(function () use ($mount, $endpoints): void {
    Route::get($mount . $endpoints['details'], EndpointController::class)->name('sealcomms.details');
    Route::post($mount . $endpoints['handshake'], EndpointController::class)->name('sealcomms.handshake');
    Route::post($mount . $endpoints['client_incidents'], EndpointController::class)->name('sealcomms.client-incidents');
    Route::post($mount . $endpoints['incidents'], EndpointController::class)->name('sealcomms.incidents');
});
