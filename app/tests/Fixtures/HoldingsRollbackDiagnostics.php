<?php

namespace Tests\Fixtures;

/** Supplemental only: a missing, incomplete or out-of-order sequence is unqualified. */
final class HoldingsRollbackDiagnostics
{
    public const LIMIT = 24;
    public const STAGES = ['guards', 'bootstrap', 'preflight', 'fixtures', 'before-snapshot',
        'invocation', 'exception-identity', 'persistence-count', 'transaction-depth',
        'after-snapshot', 'snapshot-equality', 'cleanup'];
    private ?string $stage = null;
    private int $emitted = 0;
    private string $case;

    public function __construct(mixed $method)
    {
        $this->case = match ($method) {
            'recalculateForProfile' => 'profile',
            'recalculateForProfileStock' => 'stock',
            'recalculateOwnerLotsForProfileStock' => 'owner-lots',
            default => 'unknown',
        };
    }

    /** Advancing means the preceding block returned normally, including captured invocation. */
    public function stage(string $stage): void
    {
        $this->passed();
        $this->stage = self::allowed($stage, self::STAGES);
        $this->publish('enter');
    }

    public function passed(): void
    {
        if ($this->stage !== null) {
            $this->publish('passed');
            $this->stage = null;
        }
    }

    public function failure(\Throwable $error): void
    {
        if ($this->stage !== null) {
            $this->publish($error instanceof \PHPUnit\Framework\SkippedTestError ? 'skipped'
                : ($error instanceof \PHPUnit\Framework\AssertionFailedError ? 'assertion-failed' : 'exception'));
            $this->stage = null;
        }
    }

    private function publish(string $result): void
    {
        if ($this->emitted++ >= self::LIMIT) {
            return;
        }
        try {
            if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted') {
                return;
            }
            $path = getenv('GITHUB_STEP_SUMMARY');
            $root = realpath((string) getenv('RUNNER_TEMP'));
            $resolved = is_string($path) ? realpath($path) : false;
            if ($root === false || $resolved === false || ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)
                || ! is_file($resolved) || is_link($path)) {
                return;
            }
            @file_put_contents($resolved, self::line($this->case, $this->stage, $result), FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Never replace an original failure or print a raw-data fallback.
        }
    }

    public static function line(mixed $case, mixed $stage, mixed $result): string
    {
        return '- H509-rollback-v1 case='.self::allowed($case, ['profile', 'stock', 'owner-lots'])
            .' stage='.self::allowed($stage, self::STAGES)
            .' result='.self::allowed($result, ['enter', 'passed', 'skipped', 'assertion-failed', 'exception'])."\n";
    }

    private static function allowed(mixed $value, array $values): string
    {
        return is_string($value) && in_array($value, $values, true) ? $value : 'unknown';
    }
}
