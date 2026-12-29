<?php

use Illuminate\Support\Facades\Route;

// This endpoint intentionally lives in the web middleware group. A same-origin
// GET fetch does not carry Origin, so Sanctum's stateful API detector may skip
// StartSession even though the browser needs a session-bound CSRF token.
Route::get('/api/auth/csrf-token', [\App\Http\Controllers\Api\AuthController::class, 'csrfToken']);

// Renewal is an explicit write, never an implicit GET bootstrap. Keep the
// ordinary CSRF, session, role and transition checks; no default provisioning.
Route::post('/api/auth/sell-resume', [\App\Http\Controllers\Api\AuthController::class, 'resumeSell'])
    ->middleware([
        \App\Http\Middleware\AuthorizeSellResume::class,
    ]);

/*
| SPA fallback: React Router (BrowserRouter) handles client paths.
| Without this, refreshing /holdings, /transactions, etc. returns 404 from Laravel.
| Never match /api/* — unknown API paths must 404 as JSON, not return this HTML shell.
*/
Route::view('/{any?}', 'app')->where('any', '^(?!api(?:/|$)).*');
