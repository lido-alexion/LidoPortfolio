<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VpsHealthSample;
use App\Models\VpsHealthDiskHourlyRollup;
use App\Services\VpsHealth\VpsHealthSampleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VpsHealthDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitor_sample_is_reduced_to_aggregate_fields_and_visible_to_admin(): void
    {
        app(VpsHealthSampleService::class)->record([
            'time' => now()->toIso8601String(),
            'status' => 'critical',
            'issues' => ['FPM listen queue is nonzero'],
            'metrics' => [
                'load1' => 2.1,
                'load_per_core' => 1.05,
                'ram_available_percent' => 22.4,
                'ram_available_bytes' => 2400000000,
                'root_used_percent' => 75.2,
                'root_disk_critical_percent' => 85,
                'root_total_bytes' => 1000,
                'root_used_bytes' => 752,
                'root_available_bytes' => 248,
                'root_available_percent' => 24.8,
                'root_inode' => ['total' => 100, 'used' => 76, 'available' => 24, 'used_percent' => 76],
                'disk_io' => ['status' => 'available', 'read_bytes_per_second' => 12.5, 'write_bytes_per_second' => 3],
                'directory_breakdown' => ['status' => 'partial', 'scanned_at' => '2026-11-27T10:00:00Z', 'paths' => [
                    ['path' => '/var/log', 'direct_file_bytes' => null, 'status' => 'unavailable'],
                ], 'reclaimable_candidates' => [
                    ['kind' => 'rotated_log_files', 'bytes' => 456, 'status' => 'partial', 'guaranteed_safe_to_delete' => true],
                ], 'visibility' => ['home' => 'unavailable: ProtectHome=yes', 'tmp' => 'unavailable: PrivateTmp=yes']],
                'swap_used_percent' => 0,
                'cpus' => 2,
                'fpm' => ['listen queue' => 3, 'active processes' => 5, 'idle processes' => 0, 'private' => 'discard this'],
                'nginx' => ['499' => 2, '502' => 3],
                'nginx_minute' => ['499' => 1],
                'private_token' => 'must not reach the database',
                '_disk_io_counters' => ['read_bytes' => 99],
            ],
        ]);

        $storedMetrics = VpsHealthSample::query()->sole()->metrics;
        $this->assertArrayNotHasKey('private_token', $storedMetrics);
        $this->assertArrayNotHasKey('private', $storedMetrics['fpm']);
        $this->assertSame(1000, $storedMetrics['root_total_bytes']);
        $this->assertSame(85, $storedMetrics['root_disk_critical_percent']);
        $this->assertSame(24.8, $storedMetrics['root_available_percent']);
        $this->assertSame(76, $storedMetrics['root_inode']['used_percent']);
        $this->assertSame(12.5, $storedMetrics['disk_io']['read_bytes_per_second']);
        $this->assertSame('2026-11-27T10:00:00Z', $storedMetrics['directory_breakdown']['scanned_at']);
        $this->assertSame('unavailable', $storedMetrics['directory_breakdown']['paths'][0]['status']);
        $this->assertNull($storedMetrics['directory_breakdown']['paths'][0]['shallow_file_bytes']);
        $this->assertFalse($storedMetrics['directory_breakdown']['reclaimable_candidates'][0]['guaranteed_safe_to_delete']);
        $this->assertSame('unavailable: ProtectHome=yes', $storedMetrics['directory_breakdown']['visibility']['home']);
        $this->assertArrayNotHasKey('_disk_io_counters', $storedMetrics);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=6')
            ->assertOk()
            ->assertJsonPath('data.range_hours', 6)
            ->assertJsonPath('data.sample_count', 1)
            ->assertJsonPath('data.latest.status', 'critical')
            ->assertJsonPath('data.latest.metrics.fpm.listen queue', 3)
            ->assertJsonPath('data.latest.metrics.private_token', null);
    }

    public function test_admin_can_request_three_day_health_history(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=72')
            ->assertOk()
            ->assertJsonPath('data.range_hours', 72);
    }

    public function test_seven_and_thirty_day_ranges_use_disk_only_hourly_rollups(): void
    {
        $admin = User::factory()->admin()->create();
        $time = now()->subDays(5)->startOfHour();
        VpsHealthDiskHourlyRollup::query()->create([
            'hour_start' => $time,
            'sampled_at' => $time->copy()->addMinutes(59),
            'metrics' => ['root_used_percent' => 81, 'root_available_bytes' => 1234],
        ]);

        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=168')
            ->assertOk()->assertJsonPath('data.history_granularity', 'hour')
            ->assertJsonPath('data.samples.0.metrics.root_used_percent', 81);
        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=720')
            ->assertOk()->assertJsonPath('data.range_hours', 720);
    }

    public function test_long_range_includes_exactly_the_requested_hour_buckets_and_keeps_sparse_history(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(30));
        $admin = User::factory()->admin()->create();
        $outside = now()->startOfHour()->subHours(720);
        $inside = now()->startOfHour()->subHours(719);
        foreach ([[$outside, 11], [$inside, 22]] as [$hour, $percent]) {
            VpsHealthDiskHourlyRollup::query()->create([
                'hour_start' => $hour,
                'sampled_at' => $hour->copy()->addMinutes(59),
                'metrics' => ['root_used_percent' => $percent],
            ]);
        }

        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=720')
            ->assertOk()
            ->assertJsonPath('data.sample_count', 1)
            ->assertJsonPath('data.samples.0.metrics.root_used_percent', 22);
    }

    public function test_directory_normalization_preserves_measured_zero_and_unavailable_null(): void
    {
        app(VpsHealthSampleService::class)->record([
            'time' => now()->toIso8601String(), 'status' => 'ok', 'issues' => [],
            'metrics' => ['directory_breakdown' => [
                'status' => 'partial',
                'paths' => [
                    ['path' => '/var/tmp', 'shallow_file_bytes' => 0, 'status' => 'available'],
                    ['path' => '/var/cache', 'shallow_file_bytes' => 0, 'status' => 'unavailable'],
                ],
                'reclaimable_candidates' => [
                    ['kind' => 'cache_files', 'bytes' => 0, 'status' => 'unavailable'],
                ],
            ]],
        ]);

        $breakdown = VpsHealthSample::query()->sole()->metrics['directory_breakdown'];
        $this->assertSame(0, $breakdown['paths'][0]['shallow_file_bytes']);
        $this->assertSame('available', $breakdown['paths'][0]['status']);
        $this->assertNull($breakdown['paths'][1]['shallow_file_bytes']);
        $this->assertSame('unavailable', $breakdown['paths'][1]['status']);
        $this->assertNull($breakdown['reclaimable_candidates'][0]['bytes']);
        $this->assertSame('unavailable', $breakdown['reclaimable_candidates'][0]['status']);
    }

    public function test_record_updates_one_disk_only_rollup_for_each_hour(): void
    {
        $time = now()->startOfHour()->addMinutes(2);
        foreach ([70, 72] as $percent) {
            app(VpsHealthSampleService::class)->record([
                'time' => $time->copy()->addMinutes($percent - 70)->toIso8601String(),
                'status' => 'ok', 'issues' => [],
                'metrics' => ['root_used_percent' => $percent, 'load1' => 4, 'private_value' => 'excluded'],
            ]);
        }

        $rollup = VpsHealthDiskHourlyRollup::query()->sole();
        $this->assertSame(72, $rollup->metrics['root_used_percent']);
        $this->assertArrayNotHasKey('load1', $rollup->metrics);
        $this->assertArrayNotHasKey('private_value', $rollup->metrics);
    }

    public function test_lido_status_is_stored_only_as_schema3_allowlist_and_never_in_disk_rollup(): void
    {
        $observed = (float) now()->format('U.u');
        $snapshot = [
            'schema_version' => 3, 'observed_at' => $observed,
            'service' => ['state' => 'active', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'boot_enabled' => true, 'restart_count' => 0],
            'boot' => ['state' => 'healthy', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'enabled' => true],
            'reconciliation' => ['state' => 'healthy', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'last_success_at' => $observed, 'cycle_count' => 1, 'version' => 'c8007328dd5429d2ee4a6d9fd667866baca5031c'],
            'database' => ['last_mutation_at' => null, 'last_mutation_age_seconds' => null], 'pending_counts' => [],
            'supervisors' => [['supervisor_id' => 'sup-test', 'project' => 'fixture', 'generation' => 1, 'lifecycle' => 'active', 'heartbeat_age_seconds' => 0, 'legacy_unmapped' => false, 'legacy_inventory' => 'reviewed', 'responsibilities' => [['kind' => 'work', 'generation' => 1, 'conflict' => false, 'project' => 'fixture', 'work_id' => 'issue-452']], 'task_evidence' => ['running' => 0, 'attempted' => 0, 'dispatch_intents' => 0, 'pending_counts' => ['ready' => 0, 'awaiting_approval' => 0, 'needs_review' => 0], 'process_liveness' => 'unknown']]],
            'event_integration' => 'not_implemented', 'errors' => [],
        ];
        app(VpsHealthSampleService::class)->record([
            'time' => now()->toIso8601String(), 'status' => 'ok', 'issues' => [],
            'metrics' => ['root_used_percent' => 12, 'lido_status' => [
                'schema_version' => 3, 'availability' => 'available', 'observed_at' => $observed, 'evaluated_at' => $observed, 'valid_until' => $observed + 120,
                'service_state' => 'active', 'service_fresh' => true, 'boot_state' => 'healthy', 'boot_fresh' => true,
                'service_valid_until' => $observed + 120, 'boot_valid_until' => $observed + 120,
                'reconciliation_state' => 'healthy', 'reconciliation_fresh' => true, 'last_success_fresh' => true,
                'reconciliation_valid_until' => $observed + 120, 'last_success_valid_until' => $observed + 120,
                'release_identity_state' => 'verified', 'service_cycle_state' => 'healthy', 'service_cycle_valid_until' => $observed + 120, 'process_liveness' => 'unknown',
                'snapshot' => $snapshot,
            ]],
        ]);
        $stored = VpsHealthSample::query()->sole()->metrics;
        $lido = $stored['lido_status'];
        $this->assertSame('unknown', $lido['process_liveness']);
        $this->assertSame('available', $lido['availability']);
        $this->assertSame(12, VpsHealthDiskHourlyRollup::query()->sole()->metrics['root_used_percent']);
        $this->assertArrayNotHasKey('lido_status', VpsHealthDiskHourlyRollup::query()->sole()->metrics);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health')
            ->assertOk()
            ->assertJsonPath('data.latest.metrics.lido_status.observed_at', $observed)
            ->assertJsonPath('data.latest.metrics.lido_status.snapshot.supervisors.0.supervisor_id', 'sup-test')
            ->assertJsonPath('data.samples.0.metrics.lido_status.snapshot', null)
            ->assertJsonPath('data.samples.0.metrics.lido_status.supervisor_count', 1)
            ->assertJsonPath('data.samples.0.metrics.lido_status.lifecycle_counts.active', 1);
    }

    public function test_lido_status_rejects_malformed_nested_fields_instead_of_projecting_them(): void
    {
        $valid = [
            'schema_version' => 3, 'availability' => 'available', 'observed_at' => 1000, 'evaluated_at' => 1000, 'valid_until' => 1120,
            'service_state' => 'active', 'service_fresh' => true, 'service_valid_until' => 1120,
            'boot_state' => 'healthy', 'boot_fresh' => true, 'boot_valid_until' => 1120,
            'reconciliation_state' => 'healthy', 'reconciliation_fresh' => true, 'reconciliation_valid_until' => 1120,
            'last_success_fresh' => true, 'last_success_valid_until' => 1120, 'release_identity_state' => 'verified',
            'service_cycle_state' => 'healthy', 'service_cycle_valid_until' => 1120, 'process_liveness' => 'unknown',
            'snapshot' => ['schema_version' => 3, 'observed_at' => 1000,
                'service' => ['state' => 'active', 'observed_at' => 1000, 'age_seconds' => 0, 'freshness' => 'fresh', 'boot_enabled' => true, 'restart_count' => 0],
                'boot' => ['state' => 'healthy', 'observed_at' => 1000, 'age_seconds' => 0, 'freshness' => 'fresh', 'enabled' => true],
                'reconciliation' => ['state' => 'healthy', 'observed_at' => 1000, 'age_seconds' => 0, 'freshness' => 'fresh', 'last_success_at' => 1000, 'cycle_count' => 1, 'version' => 'c8007328dd5429d2ee4a6d9fd667866baca5031c'],
                'database' => ['last_mutation_at' => null, 'last_mutation_age_seconds' => null], 'pending_counts' => [], 'supervisors' => [], 'event_integration' => 'unknown', 'errors' => []],
        ];
        $this->assertSame('available', app(VpsHealthSampleService::class)->normalizeLidoStatus($valid)['availability']);
        foreach ([
            static function (&$v) { $v['snapshot']['service']['state'] = ['active']; },
            static function (&$v) { $v['snapshot']['reconciliation']['version'] = ['private payload']; },
            static function (&$v) { $v['snapshot']['supervisors'][] = ['supervisor_id' => 'safe', 'task_id' => 'secret']; },
            static function (&$v) { $v['snapshot']['pending_counts']['unsafe/path'] = 1; },
            static function (&$v) { $v['snapshot']['errors'][] = 'credential-secret'; },
            static function (&$v) { $v['service_cycle_state'] = 'failed'; },
        ] as $mutate) {
            $candidate = $valid; $mutate($candidate);
            app(VpsHealthSampleService::class)->record(['time' => now()->toIso8601String(), 'status' => 'ok', 'issues' => [], 'metrics' => ['lido_status' => $candidate]]);
            $stored = VpsHealthSample::query()->latest('id')->first()->metrics['lido_status'];
            $this->assertSame('unavailable', $stored['availability']);
            $this->assertNull($stored['snapshot']);
        }
    }

    public function test_historical_health_samples_without_lido_status_remain_supported(): void
    {
        app(VpsHealthSampleService::class)->record([
            'time' => now()->toIso8601String(), 'status' => 'ok', 'issues' => [], 'metrics' => ['load1' => 1],
        ]);
        $this->assertSame('unavailable', VpsHealthSample::query()->sole()->metrics['lido_status']['availability']);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/vps-health')
            ->assertOk()->assertJsonPath('data.samples.0.metrics.lido_status.availability', 'unavailable');
    }

    public function test_server_expiry_clears_an_old_normalized_lido_snapshot(): void
    {
        $observed = now()->subSeconds(121)->timestamp;
        $snapshot = ['schema_version' => 3, 'observed_at' => $observed,
            'service' => ['state' => 'active', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'boot_enabled' => true, 'restart_count' => 0],
            'boot' => ['state' => 'healthy', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'enabled' => true],
            'reconciliation' => ['state' => 'healthy', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'last_success_at' => $observed, 'cycle_count' => 1, 'version' => 'c8007328dd5429d2ee4a6d9fd667866baca5031c'],
            'database' => ['last_mutation_at' => null, 'last_mutation_age_seconds' => null], 'pending_counts' => [], 'supervisors' => [], 'event_integration' => 'unknown', 'errors' => []];
        app(VpsHealthSampleService::class)->record(['time' => now()->toIso8601String(), 'status' => 'ok', 'issues' => [], 'metrics' => ['lido_status' => [
            'schema_version' => 3, 'availability' => 'available', 'observed_at' => $observed, 'evaluated_at' => $observed, 'valid_until' => $observed + 120,
            'service_state' => 'active', 'service_fresh' => true, 'service_valid_until' => $observed + 120,
            'boot_state' => 'healthy', 'boot_fresh' => true, 'boot_valid_until' => $observed + 120,
            'reconciliation_state' => 'healthy', 'reconciliation_fresh' => true, 'reconciliation_valid_until' => $observed + 450,
            'last_success_fresh' => true, 'last_success_valid_until' => $observed + 450, 'release_identity_state' => 'verified',
            'service_cycle_state' => 'healthy', 'service_cycle_valid_until' => $observed + 120, 'process_liveness' => 'unknown', 'snapshot' => $snapshot,
        ]]]);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/vps-health')
            ->assertOk()->assertJsonPath('data.latest.metrics.lido_status.availability', 'unavailable')
            ->assertJsonPath('data.latest.metrics.lido_status.snapshot', null);
    }

    public function test_server_expiry_preserves_independently_fresh_service_evidence(): void
    {
        $observed = (float) now()->format('U.u') - 1;
        $recAt = $observed - 400;
        $snapshot = ['schema_version' => 3, 'observed_at' => $observed,
            'service' => ['state' => 'active', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'boot_enabled' => true, 'restart_count' => 1],
            'boot' => ['state' => 'healthy', 'observed_at' => $observed, 'age_seconds' => 0, 'freshness' => 'fresh', 'enabled' => true],
            'reconciliation' => ['state' => 'healthy', 'observed_at' => $recAt, 'age_seconds' => 400, 'freshness' => 'fresh', 'last_success_at' => $recAt, 'cycle_count' => 2, 'version' => 'c8007328dd5429d2ee4a6d9fd667866baca5031c'],
            'database' => ['last_mutation_at' => null, 'last_mutation_age_seconds' => null], 'pending_counts' => [], 'supervisors' => [], 'event_integration' => 'unknown', 'errors' => []];
        app(VpsHealthSampleService::class)->record(['time' => now()->toIso8601String(), 'status' => 'ok', 'issues' => [], 'metrics' => ['lido_status' => [
            'schema_version' => 3, 'availability' => 'available', 'observed_at' => $observed, 'evaluated_at' => $observed, 'valid_until' => $observed + 120,
            'service_state' => 'active', 'service_fresh' => true, 'service_valid_until' => $observed + 120,
            'boot_state' => 'healthy', 'boot_fresh' => true, 'boot_valid_until' => $observed + 120,
            'reconciliation_state' => 'healthy', 'reconciliation_fresh' => true, 'reconciliation_valid_until' => $recAt + 450,
            'last_success_fresh' => true, 'last_success_valid_until' => $recAt + 450, 'release_identity_state' => 'verified',
            'service_cycle_state' => 'healthy', 'service_cycle_valid_until' => $recAt + 450, 'process_liveness' => 'unknown', 'snapshot' => $snapshot,
        ]]]);

        $this->travelTo(now()->addSeconds(52));
        try {
            $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/vps-health')
                ->assertOk()->assertJsonPath('data.latest.metrics.lido_status.availability', 'available')
                ->assertJsonPath('data.latest.metrics.lido_status.snapshot', null)
                ->assertJsonPath('data.latest.metrics.lido_status.display_snapshot.service.state', 'active')
                ->assertJsonPath('data.latest.metrics.lido_status.display_snapshot.service.restart_count', 1)
                ->assertJsonPath('data.latest.metrics.lido_status.display_snapshot.reconciliation.state', 'unknown')
                ->assertJsonPath('data.latest.metrics.lido_status.service_cycle_state', 'unknown');
        } finally {
            $this->travelBack();
        }
    }

    public function test_api_revalidates_legacy_stored_nested_lido_values(): void
    {
        VpsHealthSample::query()->create(['sampled_at' => now(), 'status' => 'ok', 'issues' => [],
            'metrics' => ['lido_status' => ['schema_version' => 3, 'availability' => 'available',
                'snapshot' => ['schema_version' => 3, 'service' => ['state' => ['active']], 'reconciliation' => ['version' => ['private']]]]]]);
        VpsHealthSample::query()->create(['sampled_at' => now()->addSecond(), 'status' => 'ok', 'issues' => [],
            'metrics' => ['lido_status' => 'legacy-private-payload']]);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/vps-health')
            ->assertOk()->assertJsonPath('data.latest.metrics.lido_status.availability', 'unavailable')
            ->assertJsonPath('data.latest.metrics.lido_status.snapshot', null)
            ->assertJsonPath('data.samples.0.metrics.lido_status.availability', 'unavailable')
            ->assertJsonPath('data.samples.1.metrics.lido_status.availability', 'unavailable');
    }

    public function test_disk_threshold_warning_is_stored_as_warning(): void
    {
        app(VpsHealthSampleService::class)->record([
            'time' => now()->toIso8601String(),
            'status' => 'warning',
            'issues' => ['root filesystem usage reached 75% threshold'],
            'metrics' => ['root_used_percent' => 75],
        ]);

        $this->assertSame('warning', VpsHealthSample::query()->sole()->status);
    }

    public function test_health_samples_api_is_admin_only_and_rejects_unsupported_ranges(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->admin()->create();

        $this->getJson('/api/v1/admin/vps-health')->assertUnauthorized();
        $this->actingAs($member)->getJson('/api/v1/admin/vps-health')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=7')->assertUnprocessable();
        $this->actingAs($admin)->getJson('/api/v1/admin/vps-health?hours=96')->assertUnprocessable();
    }

    public function test_old_samples_are_pruned_after_96_hours(): void
    {
        $this->travelTo(now()->startOfHour());
        $expired = VpsHealthSample::query()->create([
            'sampled_at' => now()->subHours(97),
            'status' => 'ok',
            'issues' => [],
            'metrics' => [],
        ]);
        $boundary = VpsHealthSample::query()->create([
            'sampled_at' => now()->subHours(96),
            'status' => 'ok',
            'issues' => [],
            'metrics' => [],
        ]);

        app(VpsHealthSampleService::class)->record([
            'time' => now()->toIso8601String(),
            'status' => 'ok',
            'issues' => [],
            'metrics' => ['load1' => 0],
        ]);

        $this->assertDatabaseMissing('portfolio_vps_health_samples', ['id' => $expired->id]);
        $this->assertDatabaseHas('portfolio_vps_health_samples', ['id' => $boundary->id]);
        $this->travelBack();
    }
}
