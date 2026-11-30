<?php

namespace Tests\Unit;

use App\Http\Middleware\RequireSessionCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

class GoogleIdentityCsrfTest extends TestCase
{
    public function test_same_origin_metadata_never_substitutes_for_the_session_token(): void
    {
        $middleware = new class extends RequireSessionCsrfToken
        {
            public function __construct() {}
            public function acceptsOrigin(Request $request): bool { return $this->hasValidOrigin($request); }
            public function acceptsToken(Request $request): bool { return $this->tokensMatch($request); }
        };

        $request = Request::create('/api/auth/google/challenge', 'POST');
        $request->headers->set('Sec-Fetch-Site', 'same-origin');
        $session = new Store('google-csrf', new ArraySessionHandler(120));
        $session->start();
        $request->setLaravelSession($session);

        $this->assertFalse($middleware->acceptsOrigin($request));
        $this->assertFalse($middleware->acceptsToken($request));
        $request->headers->set('X-CSRF-TOKEN', str_repeat('x', 40));
        $this->assertFalse($middleware->acceptsToken($request));
        $request->headers->set('X-CSRF-TOKEN', $session->token());
        $this->assertTrue($middleware->acceptsToken($request));
    }
}
