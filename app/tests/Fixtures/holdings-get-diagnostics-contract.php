<?php

require_once __DIR__.'/HoldingsGetDiagnostics.php';
require_once __DIR__.'/holdings-get-statement-contract.php';

use Tests\Fixtures\HoldingsGetDiagnostics as Diagnostics;

/** Pure synthetic checks: no Composer, app bootstrap, connections or services. */
function checkHoldingsGetDiagnostics(callable $check): void
{
    checkHoldingsGetStatements($check);
    $secret = "synthetic-private-value\n::error::not-public";
    $sql = 'insert into `portfolio_holdings` (`profile_id`) values (?)';
    $duplicate = ['23000', 1062, "Duplicate entry '$secret' for key 'portfolio_holdings.pph_prof_stock_owner_uq'"];
    $check(Diagnostics::databaseCategory($duplicate, $sql) === 'owner-duplicate', 'exact duplicate');
    $bare = ['23000', 1062, "Duplicate entry '$secret' for key 'pph_prof_stock_owner_uq'"];
    $check(Diagnostics::databaseCategory($bare, $sql) === 'owner-duplicate', 'bare index');
    foreach ([
        [['23000', 1062, "for key 'pph_prof_stock_owner_uq_extra'"], $sql],
        [['23000', 1062, "for key 'other.pph_prof_stock_owner_uq'"], $sql],
        [$duplicate, 'select * from portfolio_holdings'],
        [$duplicate, 'insert into other_table (id) values (?)'],
        [['23000', 1452, $duplicate[2]], $sql],
    ] as [$info, $query]) {
        $check(Diagnostics::databaseCategory($info, $query) === 'other-integrity', 'non-target integrity');
    }
    // The duplicate value is untrusted text. Only the terminal key field may
    // identify the index, even when the value contains plausible key syntax.
    foreach ([
        "Duplicate entry \"synthetic for key 'pph_prof_stock_owner_uq'\" for key 'some_other_unique_key'",
        "Duplicate entry \"synthetic for key 'portfolio_holdings.pph_prof_stock_owner_uq'\" for key 'some_other_unique_key'",
        "Duplicate entry \"synthetic for key 'pph_prof_stock_owner_uq'\nmore\" for key 'some_other_unique_key'",
        "Duplicate entry 'synthetic' for key 'pph_prof_stock_owner_uq' trailing text",
        "Duplicate entry 'synthetic' for key 'pph_prof_stock_owner_uq'\n",
        "Duplicate entry 'synthetic' for key 'pph_prof_stock_owner_uq\"",
        "Duplicate entry 'synthetic' for key \"pph_prof_stock_owner_uq'",
    ] as $message) {
        $category = Diagnostics::databaseCategory(['23000', 1062, $message], $sql);
        $check($category === 'other-integrity', 'reject non-terminal or malformed key');
        $check(Diagnostics::race(['holding-insert', 'holding-insert'], [
            ['status' => 200, 'exception' => 'none'], ['status' => 500, 'exception' => $category],
        ]) === 'not-established', 'adversarial message cannot establish race');
    }
    $doubleQuoted = ['23000', 1062, "Duplicate entry 'synthetic' for key \"portfolio_holdings.pph_prof_stock_owner_uq\""];
    $check(Diagnostics::databaseCategory($doubleQuoted, $sql) === 'owner-duplicate', 'paired double-quoted terminal key');
    $check(Diagnostics::databaseCategory(['HY000', 1205, $secret], $sql) === 'lock-timeout', 'lock timeout');
    $check(Diagnostics::databaseCategory(['40001', 1213, $secret], $sql) === 'deadlock', 'deadlock');
    $check(Diagnostics::databaseCategory([], $secret) === 'other', 'unknown SQL');
    $check(Diagnostics::exceptionCategory(new RuntimeException($secret)) === 'other', 'non-query exception');
    $phases = [101 => 'holding-insert', 102 => 'holding-insert'];
    $responses = [['status' => 200, 'exception' => 'none'], ['status' => 500, 'exception' => 'owner-duplicate']];
    $check(Diagnostics::race($phases, $responses) === 'intended-race', 'qualified race');
    foreach ([[], ['holding-insert'], ['profile-admission', 'profile-admission'], ['holding-insert', 'profile-admission']] as $unqualified) {
        $check(Diagnostics::race($unqualified, $responses) === 'not-established', 'unqualified schedule');
    }
    foreach ([[], [$responses[1]], [['status' => 500, 'exception' => 'other'], $responses[0]],
        [['status' => 200, 'exception' => 'owner-duplicate'], $responses[0]]] as $unqualified) {
        $check(Diagnostics::race($phases, $unqualified) === 'not-established', 'unqualified response');
    }
    foreach ([200 => 'ok', 401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not-found',
        422 => 'client-error', 500 => 'server-error', 302 => 'other'] as $code => $category) {
        $check(Diagnostics::httpCategory($code) === $category, 'HTTP category');
    }
    $object = new class {
        public function __toString(): string { throw new RuntimeException('Never stringify inputs'); }
    };
    foreach ([$secret, $object, [], null, 123] as $invalid) {
        $line = Diagnostics::line($invalid, $invalid, $invalid, $invalid,
            [0 => ['http' => $invalid, 'exception' => $invalid, 'phase' => $invalid, 'statement' => $invalid], 1 => $invalid]);
        $check(! str_contains($line, 'synthetic-private-value') && substr_count($line, "\n") === 1, 'no injection');
        $check((bool) preg_match('/^- H509-v2 (?:[a-z0-9]+=[a-z-]+ ?)+\n$/D', $line), 'fixed grammar');
        $check(strlen($line) < 400, 'bounded line');
    }

    // Exercise the actual append path with a temporary synthetic summary only.
    // Restore every environment value; never configure a database.
    $keys = ['GITHUB_ACTIONS', 'RUNNER_ENVIRONMENT', 'RUNNER_TEMP', 'GITHUB_STEP_SUMMARY'];
    $saved = array_combine($keys, array_map('getenv', $keys));
    $directory = sys_get_temp_dir().'/h509_diagnostic_contract_'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $path = $directory.'/summary';
    file_put_contents($path, "existing\n");
    ob_start();
    try {
        putenv('GITHUB_ACTIONS=true');
        putenv('RUNNER_ENVIRONMENT=github-hosted');
        putenv('RUNNER_TEMP='.$directory);
        putenv('GITHUB_STEP_SUMMARY='.$path);
        $diagnostics = new Diagnostics('mixed-get');
        $diagnostics->stage('barrier');
        $diagnostics->waits($phases);
        $diagnostics->worker(0, 500, 'owner-duplicate', 'complete', 'holdings-insert');
        $diagnostics->worker(1, $secret, $secret, $secret);
        for ($i = 0; $i < Diagnostics::LIMIT + 10; $i++) {
            $diagnostics->publish('intended-race');
        }
        $contents = file_get_contents($path);
        $check(str_starts_with($contents, "existing\n"), 'append preserves existing summary');
        $check(substr_count($contents, 'H509-v2') === Diagnostics::LIMIT, 'emission cap');
        $check(strlen($contents) < 20000 && ! str_contains($contents, 'synthetic-private-value'), 'total bounded and sanitized');
        $check(str_contains($contents, 'worker0=server-error phase0=complete exception0=owner-duplicate statement0=holdings-insert'), 'worker classification');

        // Exercise the parent's real supplemental decoder, including failed launchers.
        foreach ([
            [json_encode(['status' => 500, 'exception' => 'deadlock', 'phase' => 'complete', 'statement' => 'holdings-insert']), true, 'server-error', 'deadlock', 'holdings-insert'],
            [json_encode(['phase' => 'bootstrap', 'exception' => 'other', 'statement' => 'holdings-delete']), false, 'process-failed', 'other', 'holdings-delete'],
            [json_encode(['status' => 500, 'statement' => $secret]), true, 'server-error', 'other', 'unknown'],
            [json_encode(['statement' => ['holdings-insert']]), true, 'invalid-output', 'other', 'unknown'],
            ['{'.$secret, true, 'invalid-output', 'other', 'unknown'],
            [str_repeat('x', Diagnostics::MAX_WORKER_BYTES + 1), true, 'invalid-output', 'other', 'unknown'],
            ['null', false, 'process-failed', 'other', 'unknown'],
        ] as [$output, $successful, $http, $exception, $statement]) {
            $decoder = new Diagnostics('mixed-get');
            $decoder->workerOutput(0, $output, $successful);
            $decoder->publish('not-established');
            $lines = explode("\n", trim(file_get_contents($path)));
            $last = end($lines);
            $check(str_contains($last, 'worker0='.$http) && str_contains($last, 'exception0='.$exception)
                && str_contains($last, 'statement0='.$statement), 'worker envelope normalization');
            $check(! str_contains($last, 'synthetic-private-value'), 'worker envelope disclosure');
        }
        $contents = file_get_contents($path);

        putenv('RUNNER_ENVIRONMENT=self-hosted');
        (new Diagnostics('mixed-get'))->publish('passed');
        $check(file_get_contents($path) === $contents, 'host guard for summary');
        putenv('RUNNER_ENVIRONMENT=github-hosted');
        putenv('GITHUB_STEP_SUMMARY='.$directory.'/absent');
        (new Diagnostics('mixed-get'))->publish('passed');
        $check(! file_exists($directory.'/absent'), 'no arbitrary file creation');
        symlink($path, $directory.'/link');
        putenv('GITHUB_STEP_SUMMARY='.$directory.'/link');
        (new Diagnostics('mixed-get'))->publish('passed');
        $check(file_get_contents($path) === $contents, 'reject symlink');
        putenv('GITHUB_STEP_SUMMARY='.$path);
        putenv('RUNNER_TEMP='.$directory.'/absent');
        (new Diagnostics('mixed-get'))->publish('passed');
        $check(file_get_contents($path) === $contents, 'reject outside runner temp');
        $original = new RuntimeException($secret);
        try {
            try { throw $original; } catch (Throwable $error) {
                (new Diagnostics('mixed-get'))->failure($error);
                throw $error;
            }
        } catch (Throwable $error) {
            $check($error === $original, 'failure identity preserved');
        }
    } finally {
        $output = ob_get_clean();
        foreach ($saved as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        if (is_link($directory.'/link')) { unlink($directory.'/link'); }
        unlink($path);
        rmdir($directory);
    }
    $check($output === '', 'no stdout fallback');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $checks = 0;
    checkHoldingsGetDiagnostics(function (bool $passed, string $label) use (&$checks): void {
        $checks++;
        if (! $passed) { throw new RuntimeException('Diagnostic contract failed: '.$label); }
    });
    echo "PASS: $checks synthetic diagnostic checks; no application bootstrap or database.\n";
}
