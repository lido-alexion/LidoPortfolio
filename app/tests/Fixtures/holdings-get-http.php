<?php

require __DIR__.'/HoldingsGetDiagnostics.php';

$phase = 'host-guard';
$exception = 'none';
$statement = 'unknown';
try {
    require __DIR__.'/holdings-get-ci-guard.php';
    assertHoldingsGetHostedEnvironment();
    $phase = 'bootstrap';
    require __DIR__.'/../../vendor/autoload.php';

    // Test-only process launcher. Real routes, middleware, auth, service and SQL;
    // no query listeners, model events, service replacements or internal barriers.
    $phase = 'input';
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (! in_array($input['uri'] ?? '', ['/api/holdings', '/api/transactions?scope=open&per_page=500'], true)
        || ! in_array($input['worker'] ?? null, [0, 1], true)
        || ! preg_match('#^'.preg_quote(sys_get_temp_dir(), '#').'/stox_holdings_get_[a-f0-9]{24}$#D', $input['directory'] ?? '')) {
        throw new LogicException('Invalid isolated GET worker input.');
    }
    $phase = 'bootstrap';
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $phase = 'connection-guard';
    assertHoldingsGetConnectionConfiguration(config('database.connections.'.config('database.default')));
    // Passive exception observation only: no stop(), false return, replacement,
    // query hook or timing gate. Laravel's normal report/render paths still run.
    $app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(
        function (\Throwable $error) use (&$exception, &$statement): void {
            \Tests\Fixtures\HoldingsGetDiagnostics::observe($error, $exception, $statement);
        }
    );
    config(['api_failure_reporting.enabled' => false]);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    $db = \Illuminate\Support\Facades\DB::connection();
    $db->statement('SET SESSION innodb_lock_wait_timeout = 30');
    $connectionId = (int) $db->selectOne('SELECT CONNECTION_ID() AS id')->id;
    $phase = 'ready';
    $ready = $input['directory'].'/ready-'.$input['worker'];
    file_put_contents($ready.'.tmp', (string) $connectionId, LOCK_EX);
    rename($ready.'.tmp', $ready);
    $phase = 'start';
    $deadline = microtime(true) + 20;
    while (! is_file($input['directory'].'/start')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('GET worker start barrier timeout.');
        }
        usleep(10_000);
    }
    $phase = 'request';
    $request = \Illuminate\Http\Request::create($input['uri'], 'GET', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
        'HTTP_X_PROFILE_ID' => (string) $input['profile'],
        'HTTP_X_STOX_AUTH_CONTEXT' => 'investor',
    ]);
    $response = $app->handle($request);
    $phase = 'response';
    $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    // Do not print failure messages/SQL/bindings. Successful data is synthetic only.
    $payload = [
        'status' => $response->getStatusCode(),
        'data' => $response->getStatusCode() === 200 ? ($body['data'] ?? null) : null,
        'connection' => (int) $db->selectOne('SELECT CONNECTION_ID() AS id')->id,
        'exception' => $exception,
        'statement' => $statement,
        'phase' => 'complete',
    ];
    $phase = 'terminate';
    $app->terminate($request, $response);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    // Only this fixed diagnostic envelope reaches the parent on launcher failure.
    // Nonzero exit preserves the parent's existing failure assertion.
    echo json_encode(['phase' => $phase,
        'exception' => \Tests\Fixtures\HoldingsGetDiagnostics::exceptionCategory($error),
        'statement' => \Tests\Fixtures\HoldingsGetDiagnostics::statementCategory($error)]);
    exit(1);
}
