<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ChatgptSupervisorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatgptSupervisorTest extends TestCase
{
    use RefreshDatabase;

    private function setupOwner(): User
    {
        $owner = User::factory()->create(['is_admin' => true]);
        config()->set('chatgpt_supervisor.owner_id', $owner->id);
        config()->set('chatgpt_supervisor.service_token', str_repeat('a', 64));
        config()->set('chatgpt_supervisor.companion_url', 'http://127.0.0.1:9298');
        Http::fake(['http://127.0.0.1:9298/*' => Http::response(['available' => true, 'state' => 'signed_in'])]);
        return $owner;
    }

    private function payload(): array
    {
        return [
            'name' => 'Morning review',
            'chat_url' => 'https://chatgpt.com/c/6b24f4a2-ce64-83ec-8c59-6537300382d0',
            'message' => 'Review the latest events.',
            'interval_seconds' => 3600,
        ];
    }

    public function test_disabled_creation_validation_and_owner_boundary(): void
    {
        $owner = $this->setupOwner();
        $other = User::factory()->create(['is_admin' => true]);
        $this->actingAs($owner)->postJson('/api/admin/chatgpt-supervisor/schedules', [
            ...$this->payload(), 'chat_url' => 'https://chatgpt.com.evil.test/c/12345678',
        ])->assertUnprocessable();
        $created = $this->postJson('/api/admin/chatgpt-supervisor/schedules', $this->payload())
            ->assertCreated()->assertJsonPath('data.enabled', false);
        $id = $created->json('data.id');
        $this->assertNotSame($this->payload()['message'], DB::table('chatgpt_schedules')->where('id', $id)->value('message_cipher'));
        $this->actingAs($other)->getJson('/api/admin/chatgpt-supervisor')->assertForbidden();
        $this->putJson('/api/admin/chatgpt-supervisor/schedules/'.$id, $this->payload())->assertForbidden();
        $this->actingAs($owner)->getJson('/api/admin/chatgpt-supervisor')->assertJsonCount(1, 'data.schedules');
    }

    public function test_claim_is_serial_and_uncertainty_blocks_all_schedules_until_reconciled(): void
    {
        $owner = $this->setupOwner();
        $service = app(ChatgptSupervisorService::class);
        $this->actingAs($owner);
        $first = $this->postJson('/api/admin/chatgpt-supervisor/schedules', $this->payload())->json('data.id');
        $second = $this->postJson('/api/admin/chatgpt-supervisor/schedules', [
            ...$this->payload(), 'name' => 'Evening review',
        ])->json('data.id');
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$first.'/run')->assertOk();
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$second.'/run')->assertOk();
        $run = $service->claim();
        $this->assertNotNull($run);
        $this->assertNull($service->claim());
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$first.'/stop')->assertOk();
        $guard = $this->withHeader('X-Stox-Companion-Token', str_repeat('a', 64))
            ->getJson('/api/internal/chatgpt/runs/'.$run['run_id'].'/guard')->assertOk();
        $guard->assertJsonPath('allowed', false);
        $service->finish($run, ['status' => 'uncertain', 'detail' => 'Outcome unknown']);
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$first.'/run')->assertStatus(409);
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$first.'/reconcile', ['outcome' => 'not_sent'])->assertOk();
        $next = $service->claim();
        $this->assertSame($second, $next['schedule_id']);
        $service->finish($next, ['status' => 'skipped', 'detail' => 'Draft preserved']);
        $this->assertSame('skipped', DB::table('chatgpt_schedules')->where('id', $second)->value('last_status'));
    }

    public function test_control_token_is_expiring_scoped_and_blocks_claims(): void
    {
        $owner = $this->setupOwner();
        $this->actingAs($owner);
        $id = $this->postJson('/api/admin/chatgpt-supervisor/schedules', $this->payload())->json('data.id');
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$id.'/run')->assertOk();
        $token = $this->postJson('/api/admin/chatgpt-supervisor/control/open')->assertOk()->json('control_token');
        $this->assertSame(64, strlen($token));
        $this->assertNull(app(ChatgptSupervisorService::class)->claim());
        $this->withHeader('X-Chatgpt-Control', str_repeat('0', 64))
            ->postJson('/api/admin/chatgpt-supervisor/control/frame')->assertForbidden();
        $this->withHeader('X-Chatgpt-Control', $token)
            ->postJson('/api/admin/chatgpt-supervisor/control/input', ['type' => 'key', 'key' => 'Control+L'])->assertUnprocessable();
        $this->postJson('/api/admin/chatgpt-supervisor/control/input', ['type' => 'conversation', 'schedule_id' => $id])->assertOk();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/control/input')
            && $request['chat_url'] === $this->payload()['chat_url']);
        $this->postJson('/api/admin/chatgpt-supervisor/control/close')->assertOk();
        $this->assertNotNull(app(ChatgptSupervisorService::class)->claim());
    }

    public function test_admin_role_removal_stops_queued_work(): void
    {
        $owner = $this->setupOwner();
        $this->actingAs($owner);
        $id = $this->postJson('/api/admin/chatgpt-supervisor/schedules', $this->payload())->json('data.id');
        $this->postJson('/api/admin/chatgpt-supervisor/schedules/'.$id.'/run')->assertOk();
        DB::table('portfolio_users')->where('id', $owner->id)->update(['is_admin' => false]);
        $this->assertNull(app(ChatgptSupervisorService::class)->claim());
    }
}
