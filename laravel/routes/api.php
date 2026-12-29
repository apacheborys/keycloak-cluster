<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The stand's protected endpoint, as the Symfony apps' /api/protected/me (TASK-073). The guard runs in provider
// mode (KEYCLOAK_USER_MODE), so the user is the local Eloquent model the token's identifier names.
Route::middleware('keycloak')->get('/protected/me', fn (Request $request) => [
    'user_identifier' => (string) $request->user()->getAuthIdentifier(),
]);
