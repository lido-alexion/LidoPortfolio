<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Public HTML only. Never open a session, compile Blade, or persist diagnostics. */
class ServeLocalSellShell
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || ! $request->is('transactions', 'holdings') || ! $request->query->has('sell')) {
            return $next($request);
        }
        if (! is_string($request->query('sell'))) {
            return $this->response('Invalid sale navigation handle.', 400);
        }

        $escape = static fn (string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $base = $escape(rtrim(parse_url((string) config('app.url'), PHP_URL_PATH) ?? '', '/'));
        try {
            // Vite reads the manifest/hot-file directly. No Blade factory/compiler
            // is invoked, including on a cold or unwritable compiled-view cache.
            $vite = app(Vite::class);
            $assets = (string) $vite->reactRefresh().(string) $vite([
                'resources/css/app.css', 'resources/js/src/styles/lido-app.css', 'resources/js/app.jsx',
            ]);
            return $this->response('<!doctype html><html lang="en"><head><meta charset="UTF-8">'
                .'<meta name="viewport" content="width=device-width, initial-scale=1.0">'
                .'<meta name="app-base" content="'.$base.'"><title>Resume Add Transaction · StoX</title>'
                .$assets.'</head><body><div id="app"><p>Session verification requires an explicit action.</p></div>'
                .'<noscript>No session was renewed. Enable JavaScript to resume.</noscript></body></html>');
        } catch (Throwable $failure) {
            // Preserve a sealed report in the response, not a database/file/queue.
            // A later explicit, authenticated resume POST validates and reports it.
            // Never expose raw exception messages (which may include secrets).
            $ticket = '';
            try {
                $ticket = Crypt::encryptString(json_encode([
                    'purpose' => 'sell-shell-failure-v1', 'expires' => time() + 3600,
                    'type' => $failure::class, 'file' => basename($failure->getFile()),
                    'line' => $failure->getLine(), 'message' => mb_substr($failure->getMessage(), 0, 2000),
                ], JSON_THROW_ON_ERROR));
            } catch (Throwable) {
                // Even an unavailable encryption key must not re-enter a writing
                // exception handler. The visible failure code remains reportable.
            }
            $retry = $escape($request->getRequestUri().($ticket !== '' ? '#sell-diagnostic='.rawurlencode($ticket) : ''));
            return $this->response('<!doctype html><html lang="en"><head><meta charset="UTF-8">'
                .'<title>Sale page unavailable</title></head><body><h1>Sale page unavailable</h1>'
                .'<p role="alert">The sale shell could not load its assets. No session was renewed and no server report was written.</p>'
                .'<p>Code: SELL_SHELL_UNAVAILABLE. Diagnostic reporting is pending explicit session verification. '
                .'Retry safely after the application assets are available; verification will submit the sealed report.</p>'
                .'<p><a href="'.$retry.'">Retry safely</a></p>'
                .($ticket !== '' ? '<label>Sealed diagnostic for support<textarea readonly>'.$escape($ticket).'</textarea></label>'
                    : '<p>The diagnostic could not be sealed. Report code SELL_SHELL_DIAGNOSTIC_UNAVAILABLE to support.</p>')
                .'</body></html>', 503);
        }
    }

    private function response(string $html, int $status = 200): Response
    {
        // Symfony response avoids view rendering and Laravel exception reporters.
        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'same-origin', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
