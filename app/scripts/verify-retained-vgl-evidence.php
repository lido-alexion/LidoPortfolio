<?php

declare(strict_types=1);

use App\Services\Bhavcopy\UdiffBhavcopyParser;
use Carbon\Carbon;

require dirname(__DIR__).'/vendor/autoload.php';

$repoRoot = dirname(__DIR__, 2);
$evidenceRoot = $argv[1] ?? $repoRoot.'/.git-isolated';
$csvPath = $evidenceRoot.'/vgl-official-20261127/verified.csv';
$manifestPath = $evidenceRoot.'/vgl-legacy-identity-evidence-review.json';
$pdfs = [
    'CML77485.pdf' => '62a58d27604c05c2407b1be3a6fde37624b57dac6f24daca3512186e1b4fc031',
    'CML77597.pdf' => 'ad2773d456a06c84ecaf0b4e40cad0e31f94002a8a4b51fe641cbc115a1a29fc',
    'CMPT77582.pdf' => 'f805d4ffe5e3d4f3aa07df1e28f3ca056add674d57cee88d5d2dee5b458471ee',
];
$expectedCsvSha = '2c2af4f26d7e76098e5e9ddcb6654fafdf6eb418b64a5f3cd8c80aed21a5685e';
$expectedRowSha = 'deb6e6666c8bc0cd6233b7bdf28ff2fb2b7d2e4e11afcb2a73529f9984730da4';

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};
$read = static function (string $path) use ($fail): string {
    $bytes = @file_get_contents($path);
    if (! is_string($bytes)) $fail("required offline evidence file is missing or unreadable: {$path}");
    return $bytes;
};

$csv = $read($csvPath);
$manifest = json_decode($read($manifestPath), true, flags: JSON_THROW_ON_ERROR);
if (! hash_equals($expectedCsvSha, hash('sha256', $csv))
    || ($manifest['receipt_binding']['source_sha256'] ?? null) !== $expectedCsvSha
    || ($manifest['scope'] ?? null) !== ['exchange' => 'NSE', 'session_date' => '2026-11-27', 'stock_id' => 2030, 'symbol' => 'VGL']
    || (int) ($manifest['source_record']['physical_line_number'] ?? 0) !== 3572
    || ! hash_equals($expectedRowSha, (string) ($manifest['source_record']['raw_line_sha256'] ?? ''))
    || ($manifest['source_record']['parsed_fields']['TradDt'] ?? null) !== '2026-11-27'
    || ($manifest['source_record']['parsed_fields']['ISIN'] ?? null) !== 'INE273D01035'
    || ($manifest['source_record']['parsed_fields']['TckrSymb'] ?? null) !== 'VGL'
    || ($manifest['source_record']['parsed_fields']['SctySrs'] ?? null) !== 'EQ'
    || ($manifest['source_record']['parsed_fields']['FinInstrmId'] ?? null) !== '13771'
    || ($manifest['source_record']['parsed_fields']['PrvsClsgPric'] ?? null) !== '52.81') {
    $fail('receipt, stock/session scope, record number, or expected row digest differs from the reviewed VGL handoff');
}

$parsed = (new UdiffBhavcopyParser())->parseForIdentityEvidence(
    $csv,
    Carbon::parse('2026-11-27'),
    'NSE',
    static fn (array $row): bool => strtoupper((string) ($row['symbol'] ?? '')) === 'VGL'
        && strtoupper((string) ($row['series'] ?? '')) === 'EQ'
        && strtoupper((string) ($row['isin'] ?? '')) === 'INE273D01035'
        && (string) ($row['scrip_code'] ?? '') === '13771',
);
$rows = $parsed['source_evidence_rows'] ?? [];
if (count($rows) !== 1) $fail('original source does not yield exactly one validated VGL row');
$row = $rows[0];
if ((int) ($row['_source_record_number'] ?? 0) !== 3572
    || ! hash_equals($expectedRowSha, (string) ($row['_source_record_sha256'] ?? ''))
    || ($row['price_date'] ?? null) !== '2026-11-27'
    || ($row['symbol'] ?? null) !== 'VGL'
    || ($row['series'] ?? null) !== 'EQ'
    || ($row['isin'] ?? null) !== 'INE273D01035'
    || (string) ($row['scrip_code'] ?? '') !== '13771'
    || (float) ($row['close_price'] ?? 0) !== 21.07) {
    $fail('parsed source row does not reproduce the exact reviewed record identity, session, and price values');
}

$packageBytes = strlen($csv);
foreach ($pdfs as $name => $expectedSha) {
    $path = $evidenceRoot.'/vgl-official-evidence/'.$name;
    $bytes = $read($path);
    if (! str_starts_with($bytes, '%PDF-') || ! hash_equals($expectedSha, hash('sha256', $bytes))) {
        $fail("official circular bytes or digest differ from the reviewed handoff: {$name}");
    }
    $packageBytes += strlen($bytes);
}
if ($packageBytes !== 1_262_076 || $packageBytes > 1_400_000) {
    $fail("evidence package size differs from reviewed expected/cap values: {$packageBytes}");
}

fwrite(STDOUT, "PASS: exact retained VGL receipt digest, extracted row 3572 and row digest, official circular digests, and package size verified offline.\n");
