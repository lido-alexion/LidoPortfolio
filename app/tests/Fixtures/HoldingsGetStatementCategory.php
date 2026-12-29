<?php

namespace Tests\Fixtures;

/**
 * Test-only statement-shape observation. No Laravel bootstrap, I/O or SQL execution.
 * Recognizes a deliberately narrow parameterized grammar, not arbitrary MySQL.
 * A category describes statement shape, never row identity or a deadlock cycle.
 */
final class HoldingsGetStatementCategory
{
    public const MAX_BYTES = 16384;

    public static function classify(mixed $sql): string
    {
        if (! is_string($sql) || $sql === '' || strlen($sql) > self::MAX_BYTES) {
            return 'unknown';
        }
        // Reject literals, comments, qualified schemas, multiple statements,
        // control bytes and unsupported syntax rather than guessing from text.
        if (preg_match('/[^a-zA-Z0-9_`?(),=* \t\r\n]/', $sql)) {
            return 'unknown';
        }
        $sql = trim(preg_replace('/[ \t\r\n]+/', ' ', $sql));
        $identifier = '(?:`[a-zA-Z_][a-zA-Z0-9_]*`|[a-zA-Z_][a-zA-Z0-9_]*)';
        $holding = '(?:`portfolio_holdings`|portfolio_holdings)';
        $profile = '(?:`portfolio_profiles`|portfolio_profiles)';
        $id = '(?:`id`|id)';
        $columns = $identifier.'(?: *, *'.$identifier.')*';
        $values = '\\?(?: *, *\\?)*';
        $assignment = $identifier.' *= *\\?';
        $where = $assignment.'(?: and '.$assignment.')*';
        $shapes = [
            'holdings-insert' => 'insert into '.$holding.' *\\('.$columns.'\\) values *\\('.$values.'\\)',
            'holdings-update' => 'update '.$holding.' set '.$assignment.'(?: *, *'.$assignment.')* where '.$where,
            'holdings-delete' => 'delete from '.$holding.' where '.$where,
            'profile-admission' => 'select \\* from '.$profile.' where '.$id.' *= *\\?(?: limit 1)? for update',
        ];
        foreach ($shapes as $category => $pattern) {
            if (preg_match('/\\A'.$pattern.'\\z/i', $sql) === 1) {
                return $category;
            }
        }
        // Unsupported syntax and other tables remain unknown. Do not conflate
        // an unrecognized statement with an established unrelated operation.
        return 'unknown';
    }
}
