<?php

require_once __DIR__.'/HoldingsGetDiagnostics.php';

use Tests\Fixtures\HoldingsGetStatementCategory as Statement;
use Tests\Fixtures\HoldingsGetDiagnostics as Diagnostics;

function checkHoldingsGetStatements(callable $check): void
{
    $assert = $check;
    $check = static fn (bool $ok) => $assert($ok, 'statement shape/disclosure');
    $cases = [
        ['insert into `portfolio_holdings` (`profile_id`, `stock_id`, `owner_key`) values (?, ?, ?)', 'holdings-insert'],
        [" \nINSERT INTO portfolio_holdings (profile_id)\nVALUES (?)\t", 'holdings-insert'],
        ['update `portfolio_holdings` set `quantity` = ?, `updated_at` = ? where `id` = ?', 'holdings-update'],
        ['delete from portfolio_holdings where profile_id = ? and stock_id = ?', 'holdings-delete'],
        ['select * from `portfolio_profiles` where `id` = ? limit 1 for update', 'profile-admission'],
        ['select * from portfolio_profiles where id = ? for update', 'profile-admission'],
    ];
    foreach ($cases as [$sql, $expected]) {
        $check(Statement::classify($sql) === $expected);
        // Error class stays independent of statement class; none establishes 1062.
        $error = Diagnostics::databaseCategory(['40001', 1213, 'synthetic-private'], $sql);
        $check($error === 'deadlock');
        $check(Diagnostics::race(['holding-insert', 'holding-insert'], [
            ['status' => 500, 'exception' => $error], ['status' => 200, 'exception' => 'none'],
        ]) === 'not-established');
    }
    $hostileObject = new class {
        public function __toString(): string { throw new RuntimeException('Must not stringify'); }
    };
    $unknown = [
        null, [], 42, false, $hostileObject, '', str_repeat('x', Statement::MAX_BYTES + 1),
        "insert into portfolio_holdings (owner_key) values ('synthetic-private')",
        'insert into other_table (profile_id) values (?)',
        'insert into portfolio_holdings_backup (id) values (?)',
        'insert into `portfolio_holdings (id) values (?)',
        'insert into portfolio_holdings` (id) values (?)',
        'insert into db.portfolio_holdings (id) values (?)',
        '/* insert into portfolio_holdings */ select 1',
        'insert ignore into portfolio_holdings (id) values (?)',
        'replace into portfolio_holdings (id) values (?)',
        'insert into portfolio_holdings (id) values (?); delete from portfolio_holdings',
        'insert into portfolio_holdings (id) values (?) -- synthetic-private',
        "insert into portfolio_holdings (id) values (?)\0",
        'insert into portfolio_holdings (id) select id from other_table',
        'update other_table set portfolio_holdings = ? where id = ?',
        'delete from portfolio_holdings where id in (?, ?)',
        'select * from portfolio_profiles where user_id = ? for update',
        'select * from portfolio_profiles where id = ?',
        'select * from portfolio_profiles where id = ? for share',
        'select * from portfolio_profiles where id = ? for update nowait',
        'select * from portfolio_profiles where id = 123 for update',
        'select * from portfolio_profiles where id = ? limit 10 for update',
        'select * from portfolio_profiles where id = ? for update trailing',
    ];
    ob_start();
    foreach ($unknown as $input) {
        $check(Statement::classify($input) === 'unknown');
    }
    // Deterministic adversarial suffixes must never become public output or a match.
    foreach ($cases as [$sql]) {
        foreach (["\n::error::synthetic-private", ';', ' /*private*/', "\x01", ' extra'] as $suffix) {
            $check(Statement::classify($sql.$suffix) === 'unknown');
        }
    }
    $check(ob_get_clean() === '');
}
