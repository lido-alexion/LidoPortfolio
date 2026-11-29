<?php

namespace App\Services;

use App\Models\IdentityConflictQuarantine;
use App\Models\Stock;
use App\Services\Bhavcopy\UdiffBhavcopyParser;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Verifies a legacy receipt's exact source bytes and a unique parsed row without resolving its quarantine. */
class LegacyIdentityEvidenceRecoveryService
{
    public function __construct(
        private readonly UdiffBhavcopyParser $parser,
        private readonly ProviderResolverService $symbols,
    ) {}

    /** @param array<int, array{url:string, file:UploadedFile}> $officialEvidence */
    public function buildPackage(
        IdentityConflictQuarantine $quarantine,
        string $sourceCsv,
        string $expectedSourceSha256,
        int $expectedRecordNumber,
        string $expectedRecordSha256,
        array $officialEvidence,
    ): array {
        if (preg_match('//u', $sourceCsv) !== 1) {
            throw ValidationException::withMessages(['source_file' => ['Original source must be valid UTF-8 CSV to preserve it byte-for-byte.']]);
        }
        $sourceSha = hash('sha256', $sourceCsv);
        if (! $this->validSha256($expectedSourceSha256) || ! hash_equals($expectedSourceSha256, $sourceSha)) {
            throw ValidationException::withMessages(['source_sha256' => ['Uploaded original source bytes do not match the declared SHA-256.']]);
        }
        if (! $this->validSha256((string) $quarantine->source_sha256)
            || ! hash_equals((string) $quarantine->source_sha256, $sourceSha)) {
            throw ValidationException::withMessages(['source_sha256' => ['Source revision does not match this exact quarantine.']]);
        }

        $evidence = (array) ($quarantine->identity_evidence ?? []);
        if (($evidence['migration'] ?? null) !== 'receipt_recovery') {
            throw ValidationException::withMessages(['quarantine' => ['Evidence attachment is limited to receipt-only legacy quarantines.']]);
        }

        $stock = Stock::query()->findOrFail($quarantine->stock_id);
        if (strtoupper((string) $stock->exchange) !== strtoupper((string) $quarantine->exchange)) {
            throw ValidationException::withMessages(['quarantine' => ['Quarantine exchange no longer matches the stock.']]);
        }
        $receipt = $this->exactReceiptEntry($quarantine, $sourceSha);
        $date = $quarantine->session_date->toDateString();
        try {
            $parsed = $this->parser->parseForIdentityEvidence($sourceCsv, Carbon::parse($date), $quarantine->exchange,
                fn (array $row): bool => $this->mapsToStock($stock, $row));
        } catch (\Throwable $exception) {
            throw ValidationException::withMessages(['source_file' => ['Original source file failed the exchange parser validation.']]);
        }
        $matches = $parsed['source_evidence_rows'];
        if (count($matches) !== 1) {
            throw ValidationException::withMessages(['source_file' => ['Source file must contain exactly one validated row mapping to this exact stock.']]);
        }
        $sourceRow = $matches[0];
        if (! $this->validSha256($expectedRecordSha256)
            || (int) $sourceRow['_source_record_number'] !== $expectedRecordNumber
            || ! hash_equals($expectedRecordSha256, (string) $sourceRow['_source_record_sha256'])) {
            throw ValidationException::withMessages(['source_record_sha256' => ['Selected source record number or byte-exact row digest does not match the validated extraction.']]);
        }

        if ($officialEvidence === [] || count($officialEvidence) > 5) {
            throw ValidationException::withMessages(['official_evidence' => ['Provide one to five reviewed official exchange documents.']]);
        }
        $documents = [];
        $documentBytes = [];
        foreach ($officialEvidence as $index => $document) {
            $url = (string) ($document['url'] ?? '');
            $file = $document['file'] ?? null;
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $path = (string) ($parts['path'] ?? '');
            $allowedHosts = $quarantine->exchange === 'NSE'
                ? ['nseindia.com', 'www.nseindia.com', 'nsearchives.nseindia.com']
                : ['bseindia.com', 'www.bseindia.com'];
            if ($scheme !== 'https' || ! in_array($host, $allowedHosts, true)
                || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)
                || ! str_ends_with(strtolower($path), '.pdf') || isset($parts['query']) || isset($parts['fragment'])
                || ! $file instanceof UploadedFile) {
                throw ValidationException::withMessages(["official_evidence.{$index}" => ['Attach the reviewed PDF from the official exchange HTTPS domain.']]);
            }
            $pdfBytes = $file->get();
            if (! is_string($pdfBytes) || ! str_starts_with($pdfBytes, '%PDF-')) {
                throw ValidationException::withMessages(["official_evidence.{$index}.file" => ['Evidence document is not a PDF.']]);
            }
            $actualSha = hash('sha256', $pdfBytes);
            if (! $this->validSha256((string) ($document['sha256'] ?? ''))
                || ! hash_equals((string) $document['sha256'], $actualSha)) {
                throw ValidationException::withMessages(["official_evidence.{$index}.sha256" => ['Uploaded official PDF does not match the declared document digest.']]);
            }
            $documents[] = ['url' => $url, 'sha256' => $actualSha, 'bytes' => strlen($pdfBytes)];
            $documentBytes[] = ['url' => $url, 'sha256' => $actualSha, 'bytes' => $pdfBytes];
        }

        $package = [
            'version' => 1,
            'scope' => ['stock_id' => (int) $quarantine->stock_id, 'exchange' => $quarantine->exchange, 'session_date' => $date],
            'canonical_stock_at_review' => ['exchange' => strtoupper((string) $stock->exchange),
                'symbol' => strtoupper(trim((string) $stock->symbol)), 'series' => strtoupper(trim((string) $stock->series)),
                'isin' => strtoupper(trim((string) $stock->isin)), 'bse_scrip_code' => trim((string) $stock->bse_scrip_code)],
            'receipt' => ['key' => $quarantine->exchange.':'.$date, 'source_sha256' => $sourceSha,
                'status' => $receipt['status'], 'failure_stage' => $receipt['failure_stage'] ?? null],
            'source_file' => ['sha256' => $sourceSha, 'bytes' => strlen($sourceCsv), 'parser' => 'UdiffBhavcopyParser'],
            'source_record' => [
                'record_number' => (int) $sourceRow['_source_record_number'],
                'record_sha256' => (string) $sourceRow['_source_record_sha256'],
                'symbol' => (string) $sourceRow['symbol'], 'series' => (string) $sourceRow['series'],
                'isin' => strtoupper(trim((string) $sourceRow['isin'])),
                'instrument_id' => (string) $sourceRow['scrip_code'],
            ],
            'official_evidence' => $documents,
        ];

        return ['package' => $package, 'documents' => $documentBytes];
    }

    /** Reparse persisted immutable source bytes when a corporate-action resolution is reviewed. */
    public function verifyPersistedSourceRecord(array $package, string $sourceBytes): void
    {
        $scope = $package['scope'] ?? [];
        $file = $package['source_file'] ?? [];
        $expected = $package['source_record'] ?? [];
        if (! $this->validSha256((string) ($file['sha256'] ?? ''))
            || ! hash_equals((string) $file['sha256'], hash('sha256', $sourceBytes))) {
            throw ValidationException::withMessages(['factor_id' => ['Persisted source revision no longer matches its verified digest.']]);
        }
        try {
            $parsed = $this->parser->parseForIdentityEvidence($sourceBytes, Carbon::parse((string) ($scope['session_date'] ?? '')), (string) ($scope['exchange'] ?? ''),
                fn (array $row): bool => strtoupper(trim((string) ($expected['isin'] ?? ''))) === strtoupper(trim((string) ($row['isin'] ?? '')))
                    && strtoupper(trim((string) ($expected['symbol'] ?? ''))) === strtoupper(trim((string) ($row['symbol'] ?? '')))
                    && strtoupper(trim((string) ($expected['series'] ?? ''))) === strtoupper(trim((string) ($row['series'] ?? '')))
                    && (string) ($expected['instrument_id'] ?? '') === (string) ($row['scrip_code'] ?? ''));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['factor_id' => ['Persisted original source no longer passes exchange parser validation.']]);
        }
        $records = array_values(array_filter($parsed['source_evidence_rows'], fn (array $row): bool =>
            (int) ($row['_source_record_number'] ?? 0) === (int) ($expected['record_number'] ?? 0)));
        $record = $records[0] ?? null;
        if (count($records) !== 1 || ! is_array($record)
            || ! hash_equals((string) ($expected['record_sha256'] ?? ''), (string) ($record['_source_record_sha256'] ?? ''))
            || strtoupper(trim((string) ($expected['isin'] ?? ''))) !== strtoupper(trim((string) ($record['isin'] ?? '')))
            || strtoupper(trim((string) ($expected['symbol'] ?? ''))) !== strtoupper(trim((string) ($record['symbol'] ?? '')))
            || strtoupper(trim((string) ($expected['series'] ?? ''))) !== strtoupper(trim((string) ($record['series'] ?? '')))
            || (string) ($expected['instrument_id'] ?? '') !== (string) ($record['scrip_code'] ?? '')) {
            throw ValidationException::withMessages(['factor_id' => ['Persisted original source row does not reproduce the reviewed exact extraction.']]);
        }
    }

    /** Stable digest for JSON columns whose object-key ordering differs by driver. */
    public static function packageDigest(array $package): string
    {
        $canonicalize = function (array $value) use (&$canonicalize): array {
            foreach ($value as &$item) {
                if (is_array($item)) $item = $canonicalize($item);
            }
            unset($item);
            if (! array_is_list($value)) ksort($value, SORT_STRING);
            return $value;
        };

        return hash('sha256', json_encode($canonicalize($package), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function exactReceiptEntry(IdentityConflictQuarantine $quarantine, string $sourceSha): array
    {
        $raw = DB::table('portfolio_settings')->where('setting_key', 'universe_price_sync_bulk_receipts_v1')->lockForUpdate()->value('setting_value');
        $document = is_string($raw) ? json_decode($raw, true) : null;
        $key = $quarantine->exchange.':'.$quarantine->session_date->toDateString();
        $entry = is_array($document) ? ($document['entries'][$key] ?? null) : null;
        $sampled = is_array($entry) ? collect($entry['identity_conflict_samples'] ?? [])->contains(
            fn ($sample) => is_array($sample) && is_numeric($sample['stock_id'] ?? null)
                && (int) $sample['stock_id'] === (int) $quarantine->stock_id,
        ) : false;
        $declaredSha = is_array($entry) ? (string) ($entry['source_revision_sha256'] ?? '') : '';
        if (! is_array($entry) || ($entry['exchange'] ?? null) !== $quarantine->exchange
            || ($entry['date'] ?? null) !== $quarantine->session_date->toDateString()
            || ! is_numeric($entry['identity_conflicts'] ?? null) || (int) $entry['identity_conflicts'] < 1
            || (($entry['status'] ?? null) !== 'identity_conflict' && ($entry['failure_stage'] ?? null) !== 'identity_validation')
            || ! $sampled || ! $this->validSha256($declaredSha) || ! hash_equals($sourceSha, $declaredSha)) {
            throw ValidationException::withMessages(['source_file' => ['No exact retained identity-conflict receipt binds this stock, exchange, session, and source revision.']]);
        }

        return $entry;
    }

    private function mapsToStock(Stock $stock, array $row): bool
    {
        if ($stock->exchange === 'NSE') {
            [$symbol, $series] = $this->symbols->parseNseTradeSymbol((string) $stock->symbol);
            $series = strtoupper(trim((string) $stock->series)) ?: $series;
            return strtoupper(trim((string) $row['symbol'])) === $symbol
                && strtoupper(trim((string) $row['series'])) === $series;
        }

        $canonicalCode = trim((string) $stock->bse_scrip_code);
        return $canonicalCode !== '' && trim((string) $row['scrip_code']) === $canonicalCode;
    }

    private function validSha256(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
