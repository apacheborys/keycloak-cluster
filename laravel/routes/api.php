<?php

use App\Http\Controllers\KeycloakJwtDebugController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The Symfony apps' routes (TASK-073, TASK-074).

// The guard runs in token mode (keycloak.security.user), as the Symfony bundle's KeycloakJwtUser: the identifier is
// the token's identifier claim without the callsign, so an exported user's is its local id.
Route::middleware('keycloak')->get('/protected/me', fn (Request $request) => [
    'user_identifier' => (string) $request->user()->getAuthIdentifier(),
    'roles' => $request->user()->getRoles(),
]);

// JWT debug endpoints: the client's acceptance service with the configured issuers and audiences.
Route::post('/keycloak/verify', [KeycloakJwtDebugController::class, 'verify']);
Route::get('/keycloak/me', [KeycloakJwtDebugController::class, 'me']);
