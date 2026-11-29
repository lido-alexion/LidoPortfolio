<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Retains immutable resolution events when the active quarantine row is reopened. */
class IdentityConflictResolutionAuditService
{
    public function append(object $quarantine): void
    {
        if (empty($quarantine->id) || empty($quarantine->resolved_at) || empty($quarantine->resolved_by)
            || empty($quarantine->resolution_type) || empty($quarantine->resolution_evidence)) {
            throw new \LogicException('Cannot append an incomplete identity quarantine resolution event.');
        }

        $evidence = $quarantine->resolution_evidence;
        if (is_string($evidence)) {
            $evidence = json_decode($evidence, true);
        }
        if (! is_array($evidence)) {
            throw new \LogicException('Identity quarantine resolution evidence must be valid structured data.');
        }
        if (! in_array((string) $quarantine->resolution_type, ['corrected_source', 'corporate_action'], true)) {
            throw new \LogicException('Identity quarantine resolution type is not supported by the audit ledger.');
        }
        if (! $quarantine->resolved_at instanceof \DateTimeInterface
            || (int) $quarantine->id < 1 || (int) $quarantine->resolved_by < 1) {
            throw new \LogicException('Identity quarantine resolution attribution and timestamp are invalid.');
        }
        $resolvedAt = $quarantine->resolved_at->format('Y-m-d H:i:s');
        $sequence = (int) DB::table('portfolio_identity_conflict_resolution_events')
            ->where('quarantine_id', (int) $quarantine->id)->max('event_sequence') + 1;
        $event = [
            'quarantine_id' => (int) $quarantine->id,
            'event_sequence' => $sequence,
            'resolved_by' => (int) $quarantine->resolved_by,
            'resolution_type' => (string) $quarantine->resolution_type,
            'resolved_at' => $resolvedAt,
            'resolution_evidence' => $this->canonicalize($evidence),
        ];
        $canonical = json_encode($this->canonicalize($event), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        DB::table('portfolio_identity_conflict_resolution_events')->insert([
            ...$event,
            'resolution_evidence' => json_encode($event['resolution_evidence'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'event_sha256' => hash('sha256', $canonical),
        ]);
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalize($item);
            }
        }
        unset($item);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
