<?php

require_once __DIR__.'/HoldingsRollbackDiagnostics.php';

use Tests\Fixtures\HoldingsRollbackDiagnostics as RollbackDiagnostics;

/** Pure synthetic contract; no Laravel, services, or database configuration. */
function checkHoldingsRollbackDiagnostics(callable $check): void
{
    $secret = "private-value\n::error::SELECT password FROM users";
    $object = new class {
        public function __toString(): string { throw new RuntimeException('must not stringify'); }
    };
    foreach ([$secret, $object, [], null, 42] as $invalid) {
        $line = RollbackDiagnostics::line($invalid, $invalid, $invalid);
        $check($line === "- H509-rollback-v1 case=unknown stage=unknown result=unknown\n", 'invalid values rejected');
    }
    foreach (['profile', 'stock', 'owner-lots'] as $case) {
        foreach (RollbackDiagnostics::STAGES as $stage) {
            foreach (['enter', 'passed', 'skipped', 'assertion-failed', 'exception'] as $result) {
                $line = RollbackDiagnostics::line($case, $stage, $result);
                $check(strlen($line) <= 256 && substr_count($line, "\n") === 1, 'bounded finite grammar');
            }
        }
    }
    $keys = ['GITHUB_ACTIONS', 'RUNNER_ENVIRONMENT', 'RUNNER_TEMP', 'GITHUB_STEP_SUMMARY'];
    $saved = array_combine($keys, array_map('getenv', $keys));
    $directory = sys_get_temp_dir().'/h509_rollback_contract_'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $path = $directory.'/summary';
    file_put_contents($path, '');
    ob_start();
    try {
        putenv('GITHUB_ACTIONS=true');
        putenv('RUNNER_ENVIRONMENT=github-hosted');
        putenv('RUNNER_TEMP='.$directory);
        putenv('GITHUB_STEP_SUMMARY='.$path);
        foreach (['recalculateForProfile' => 'profile', 'recalculateForProfileStock' => 'stock',
            'recalculateOwnerLotsForProfileStock' => 'owner-lots'] as $method => $case) {
            file_put_contents($path, "existing\n");
            $d = new RollbackDiagnostics($method);
            foreach (RollbackDiagnostics::STAGES as $stage) { $d->stage($stage); }
            $d->passed();
            $expected = "existing\n";
            foreach (RollbackDiagnostics::STAGES as $stage) {
                foreach (['enter', 'passed'] as $result) { $expected .= RollbackDiagnostics::line($case, $stage, $result); }
            }
            $check(file_get_contents($path) === $expected, 'complete ordered sequence and case mapping');
            for ($i = 0; $i < 30; $i++) { $d->stage($secret); $d->failure(new RuntimeException($secret)); }
            $check(file_get_contents($path) === $expected, 'hard per-instance cap');
        }
        $errors = [[new RuntimeException($secret), 'exception']];
        if (class_exists(\PHPUnit\Framework\AssertionFailedError::class)) {
            $errors[] = [new \PHPUnit\Framework\AssertionFailedError($secret), 'assertion-failed'];
            $errors[] = [new \PHPUnit\Framework\SkippedWithMessageException($secret), 'skipped'];
        }
        foreach ($errors as [$original, $result]) {
            foreach (RollbackDiagnostics::STAGES as $failedStage) {
                foreach ([false, true] as $cleanupFails) {
                    file_put_contents($path, '');
                    $d = new RollbackDiagnostics('recalculateForProfile');
                    try {
                        try {
                            foreach (RollbackDiagnostics::STAGES as $stage) {
                                $d->stage($stage);
                                if ($stage === $failedStage) { throw $original; }
                            }
                        } catch (Throwable $error) { $d->failure($error); throw $error; }
                    } catch (Throwable $error) { $check($error === $original, 'original throwable identity'); }
                    if ($failedStage !== 'cleanup') {
                        $d->stage('cleanup');
                        if ($cleanupFails) { $d->failure(new RuntimeException($secret)); } else { $d->passed(); }
                    }
                    $contents = file_get_contents($path);
                    $expected = '';
                    foreach (RollbackDiagnostics::STAGES as $stage) {
                        $expected .= RollbackDiagnostics::line('profile', $stage, 'enter');
                        $expected .= RollbackDiagnostics::line('profile', $stage, $stage === $failedStage ? $result : 'passed');
                        if ($stage === $failedStage) { break; }
                    }
                    if ($failedStage !== 'cleanup') {
                        $expected .= RollbackDiagnostics::line('profile', 'cleanup', 'enter');
                        $expected .= RollbackDiagnostics::line('profile', 'cleanup', $cleanupFails ? 'exception' : 'passed');
                    }
                    $check($contents === $expected, 'precise failure stage and independent cleanup');
                    $check(! str_contains($contents, 'private-value') && substr_count($contents, "\n") <= 24, 'no error data or overflow');
                }
            }
        }
        $contents = file_get_contents($path);
        $attempt = static function (): void {
            $d = new RollbackDiagnostics('recalculateForProfile');
            $d->stage('guards');
            $d->failure(new RuntimeException('private-value'));
        };
        foreach (['GITHUB_ACTIONS' => 'false', 'RUNNER_ENVIRONMENT' => 'self-hosted',
            'RUNNER_TEMP' => $directory.'/missing', 'GITHUB_STEP_SUMMARY' => $directory.'/missing'] as $key => $value) {
            $old = getenv($key);
            putenv($key.'='.$value);
            $attempt();
            putenv($key.'='.$old);
            $check(file_get_contents($path) === $contents && ! file_exists($directory.'/missing'), 'publication guard');
        }
        symlink($path, $directory.'/link');
        putenv('GITHUB_STEP_SUMMARY='.$directory.'/link');
        $attempt();
        $check(file_get_contents($path) === $contents, 'reject summary symlink');
        putenv('GITHUB_STEP_SUMMARY='.$directory);
        $attempt();
        $check(file_get_contents($path) === $contents, 'reject non-file');
        putenv('GITHUB_STEP_SUMMARY='.$path);
        // Exercise an unwritable existing file on unprivileged processes.
        // A throwing error handler must also remain result-neutral.
        set_error_handler(static function (): never { throw new RuntimeException('synthetic write failure'); });
        try {
            chmod($path, 0400);
            $beforeWrite = file_get_contents($path);
            $attempt();
            if (! is_writable($path)) {
                $check(file_get_contents($path) === $beforeWrite, 'write failure is silent and neutral');
            }
        } finally {
            chmod($path, 0600);
            restore_error_handler();
        }
    } finally {
        $output = ob_get_clean();
        foreach ($saved as $key => $value) { putenv($value === false ? $key : $key.'='.$value); }
        if (is_link($directory.'/link')) { unlink($directory.'/link'); }
        unlink($path);
        rmdir($directory);
    }
    $check($output === '', 'no stdout fallback');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $checks = 0;
    checkHoldingsRollbackDiagnostics(function (bool $passed, string $label) use (&$checks): void {
        $checks++;
        if (! $passed) { throw new RuntimeException('Rollback diagnostic contract failed: '.$label); }
    });
    echo "PASS: $checks synthetic rollback diagnostic checks; no application or database.\n";
}
