<?php

namespace Tests\Fixtures;

/**
 * Test-only disclosure boundary. All public text is assembled from finite enums;
 * never pass exception text, query text, row data or subprocess output to publish().
 * GITHUB_STEP_SUMMARY survives canonical stdout capture without changing CI gates.
 * https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-commands#adding-a-job-summary
 * The canonical artifact remains authoritative; this summary is supplemental.
 */
final class HoldingsGetDiagnostics
{
    public const LIMIT = 48;
    private const STAGES = ['host-guard', 'bootstrap', 'connection-guard', 'schema-preflight',
        'fixtures', 'serial-transactions', 'serial-holdings', 'serial-invariant', 'gate-setup',
        'workers-ready', 'barrier', 'worker-result', 'ledger-invariant', 'foreign-invariant',
        'holdings-invariant', 'response-invariant', 'repeat-invariant', 'cleanup', 'complete'];
    private const RESULTS = ['enter', 'passed', 'assertion-failed', 'exception', 'timeout',
        'early-exit', 'qualified-insert', 'qualified-admission', 'mixed', 'intended-race', 'not-established'];
    private const HTTP = ['pending', 'ok', 'unauthenticated', 'forbidden', 'not-found',
        'client-error', 'server-error', 'other', 'process-failed', 'invalid-output'];
    private const EXCEPTIONS = ['none', 'owner-duplicate', 'other-integrity', 'deadlock', 'lock-timeout', 'other'];
    private const WORKER_STAGES = ['host-guard', 'input', 'bootstrap', 'connection-guard', 'ready', 'start', 'request', 'response', 'terminate', 'complete'];
    private const WAITS = ['none', 'one', 'two', 'mixed'];
    private string $stage = 'host-guard';
    private int $emitted = 0;
    private array $workers = [];
    private string $waits = 'none';

    public function __construct(private string $case) {}

    public function stage(string $stage): void
    {
        $this->stage = self::allowed($stage, self::STAGES);
        $this->publish('enter');
    }

    public function worker(int $slot, mixed $status, mixed $exception, mixed $phase = 'complete'): void
    {
        if (! in_array($slot, [0, 1], true)) {
            return;
        }
        $this->workers[$slot] = [
            'http' => is_int($status) ? self::httpCategory($status) : self::allowed($status, self::HTTP),
            'exception' => self::allowed($exception, self::EXCEPTIONS),
            'phase' => self::allowed($phase, self::WORKER_STAGES),
        ];
    }

    public function waits(array $phases): void
    {
        $this->waits = count($phases) === 0 ? 'none' : (count($phases) === 1 ? 'one'
            : (count(array_unique($phases)) === 1 ? 'two' : 'mixed'));
    }

    public function failure(\Throwable $error): void
    {
        $this->publish($error instanceof \PHPUnit\Framework\AssertionFailedError ? 'assertion-failed' : 'exception');
    }

    public function publish(string $result): void
    {
        if ($this->emitted++ >= self::LIMIT) {
            return;
        }
        // Never print a fallback or throw here: preserve the original PHPUnit
        // failure, including if cleanup or the evidence channel itself fails.
        if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted') {
            return;
        }
        try {
            $this->append($result);
        } catch (\Throwable) {
            // Evidence is best effort; it must not replace the original failure.
        }
    }

    private function append(string $result): void
    {
        $path = getenv('GITHUB_STEP_SUMMARY');
        $root = realpath((string) getenv('RUNNER_TEMP'));
        $resolved = is_string($path) ? realpath($path) : false;
        if ($root === false || $resolved === false || ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)
            || ! is_file($resolved) || is_link($path)) {
            return;
        }
        $line = self::line($this->case, $this->stage, $result, $this->waits, $this->workers);
        @file_put_contents($resolved, $line, FILE_APPEND | LOCK_EX);
    }

    public static function line(mixed $case, mixed $stage, mixed $result, mixed $waits, array $workers): string
    {
        $fields = ['case' => self::allowed($case, ['mixed-get', 'holdings-get']),
            'stage' => self::allowed($stage, self::STAGES), 'result' => self::allowed($result, self::RESULTS),
            'waiters' => self::allowed($waits, self::WAITS)];
        foreach ([0, 1] as $slot) {
            $row = is_array($workers[$slot] ?? null) ? $workers[$slot] : [];
            $fields['worker'.$slot] = self::allowed($row['http'] ?? 'pending', self::HTTP);
            $fields['phase'.$slot] = self::allowed($row['phase'] ?? 'unknown', self::WORKER_STAGES);
            $fields['exception'.$slot] = self::allowed($row['exception'] ?? 'none', self::EXCEPTIONS);
        }
        $parts = [];
        foreach ($fields as $key => $value) {
            $parts[] = $key.'='.$value;
        }
        return '- H509-v1 '.implode(' ', $parts)."\n";
    }

    public static function httpCategory(int $status): string
    {
        return match (true) {
            $status === 200 => 'ok', $status === 401 => 'unauthenticated',
            $status === 403 => 'forbidden', $status === 404 => 'not-found',
            $status >= 400 && $status < 500 => 'client-error',
            $status >= 500 && $status < 600 => 'server-error', default => 'other',
        };
    }

    /** Inspect in memory only; the result is always one fixed enum, never text. */
    public static function exceptionCategory(\Throwable $error): string
    {
        if (! $error instanceof \Illuminate\Database\QueryException) {
            return 'other';
        }
        try {
            return self::databaseCategory($error->errorInfo ?? [], $error->getSql());
        } catch (\Throwable) {
            // Passive observation must not interfere with normal error handling.
            return 'other';
        }
    }

    public static function databaseCategory(array $info, string $sql): string
    {
        $state = $info[0] ?? null;
        $number = (int) ($info[1] ?? 0);
        if ($number === 1213) {
            return 'deadlock';
        }
        if ($number === 1205) {
            return 'lock-timeout';
        }
        // Match only the terminal key field with paired quotes and an absolute
        // end anchor. A duplicate value can itself contain fake key tokens.
        // Reject suffixes (including newlines) and malformed fields conservatively.
        if ($state === '23000' && $number === 1062
            && preg_match('/^\s*insert\s+into\s+`?portfolio_holdings`?\s*\(/i', $sql)
            && preg_match('/ for key ([\x27\x22])(?:portfolio_holdings\.)?pph_prof_stock_owner_uq\1\z/', (string) ($info[2] ?? ''))) {
            return 'owner-duplicate';
        }
        return $state === '23000' ? 'other-integrity' : 'other';
    }

    public static function race(array $phases, array $responses): string
    {
        if (count($phases) !== 2 || array_values(array_unique($phases)) !== ['holding-insert'] || count($responses) !== 2) {
            return 'not-established';
        }
        foreach ($responses as $response) {
            if (is_array($response) && ($response['status'] ?? null) === 500
                && ($response['exception'] ?? null) === 'owner-duplicate') {
                return 'intended-race';
            }
        }
        return 'not-established';
    }

    private static function allowed(mixed $value, array $values): string
    {
        return is_string($value) && in_array($value, $values, true) ? $value : 'unknown';
    }
}
