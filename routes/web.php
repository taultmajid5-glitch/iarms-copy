<?php

use Illuminate\Support\Facades\Route;

// Catch-all route to serve the React SPA, excluding /api/ routes
Route::get('/{any?}', function () {
    return view('app');
})->where('any', '^(?!api).*$');
