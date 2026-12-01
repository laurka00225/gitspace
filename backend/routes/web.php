<?php

use Illuminate\Support\Facades\Route;

// L'interface est servie par l'application Angular (dossier frontend) ; le back-end n'expose que l'API.
Route::get('/', fn () => response()->json(['application' => config('app.name'), 'api' => url('/api')]));
