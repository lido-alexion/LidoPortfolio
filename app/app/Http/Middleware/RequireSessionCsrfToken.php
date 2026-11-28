<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

/** Require the explicit per-session token even for same-origin Fetch Metadata. */
class RequireSessionCsrfToken extends ValidateCsrfToken
{
    protected function hasValidOrigin($request)
    {
        return false;
    }
}
