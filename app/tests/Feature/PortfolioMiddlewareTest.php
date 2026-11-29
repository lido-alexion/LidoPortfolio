<?php

namespace Tests\Feature;

use App\Models\PortfolioProfile;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortfolioMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }

    public function test_default_portfolio_used_when_profile_header_missing(): void
    {
        $user = User::query()->create([
            'name' => 'Middleware User',
            'email' => 'mw-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $defaultProfile = $this->defaultPortfolioFor($user);
        $stock = Stock::query()->create([
            'symbol' => 'MW1',
            'exchange' => 'NSE',
            'name' => 'MW Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Transaction::query()->create([
            'profile_id' => $defaultProfile->id,
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 1,
            'price' => 100,
            'fees' => 0,
            'transaction_date' => '2026-01-01',
        ]);

        $response = $this->actingAs($user)->getJson('/api/transactions?scope=all');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
    }

    public function test_admin_auth_transition_and_google_identity_routes_skip_portfolio_resolution(): void
    {
        $admin = User::query()->create([
            'name' => 'Portfolio-free admin',
            'email' => 'transition-admin-'.Str::random(8).'@example.test',
            'password' => 'password123',
            'is_admin' => true,
        ]);

        $this->actingAs($admin)
            ->postJson('/api/auth/transition', ['transition_id' => str_repeat('b', 64)])
            ->assertOk();
        $this->actingAs($admin)->getJson('/api/auth/google/identity')->assertOk();
        $this->actingAs($admin)->postJson('/api/auth/google/challenge', ['transition_id' => str_repeat('b', 64)])
            ->assertOk();
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('portfolio_profiles')->count());
    }

    public function test_profile_header_scopes_transaction_list(): void
    {
        $user = User::query()->create([
            'name' => 'Header User',
            'email' => 'hdr-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $defaultProfile = $this->defaultPortfolioFor($user);
        $otherProfile = $this->createPortfolioProfile($user, 'Other', false);
        $stock = Stock::query()->create([
            'symbol' => 'HDR1',
            'exchange' => 'NSE',
            'name' => 'Header Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        Transaction::query()->create([
            'profile_id' => $defaultProfile->id,
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 1,
            'price' => 10,
            'fees' => 0,
            'transaction_date' => '2026-01-01',
        ]);
        Transaction::query()->create([
            'profile_id' => $otherProfile->id,
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 2,
            'price' => 20,
            'fees' => 0,
            'transaction_date' => '2026-01-02',
        ]);
        Transaction::query()->create([
            'profile_id' => $otherProfile->id,
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 3,
            'price' => 30,
            'fees' => 0,
            'transaction_date' => '2026-01-03',
        ]);

        $defaultResponse = $this->actingAs($user)
            ->withHeader('X-Profile-Id', (string) $defaultProfile->id)
            ->getJson('/api/transactions?scope=all');
        $defaultResponse->assertOk();
        $this->assertCount(1, $defaultResponse->json('data'));

        $otherResponse = $this->actingAs($user)
            ->withHeader('X-Profile-Id', (string) $otherProfile->id)
            ->getJson('/api/transactions?scope=all');
        $otherResponse->assertOk();
        $this->assertCount(2, $otherResponse->json('data'));
    }

    public function test_foreign_profile_id_returns_not_found(): void
    {
        $user = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $this->defaultPortfolioFor($user);

        $other = User::query()->create([
            'name' => 'Other',
            'email' => 'other-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $otherProfile = $this->defaultPortfolioFor($other);

        $this->actingAs($user)
            ->withHeader('X-Profile-Id', (string) $otherProfile->id)
            ->getJson('/api/transactions?scope=all')
            ->assertNotFound();
    }

    public function test_profile_selection_aliases_and_foreign_query_values_preserve_ownership_boundary(): void
    {
        $owner = User::factory()->create();
        $ownedProfile = $this->defaultPortfolioFor($owner);
        $otherOwnedProfile = $this->createPortfolioProfile($owner, 'Other owned profile', false);
        $foreignUser = User::factory()->create();
        $foreignProfile = $this->defaultPortfolioFor($foreignUser);

        $this->actingAs($owner)
            ->withHeader('X-Portfolio-Id', (string) $otherOwnedProfile->id)
            ->getJson('/api/portfolios')
            ->assertOk();

        $this->actingAs($owner)
            ->withoutHeader('X-Portfolio-Id')
            ->getJson('/api/portfolios?portfolio_id='.$ownedProfile->id)
            ->assertOk();

        $this->actingAs($owner)
            ->withoutHeader('X-Portfolio-Id')
            ->getJson('/api/portfolios?portfolio_id='.$foreignProfile->id)
            ->assertNotFound();
    }

    public function test_deleted_profile_cannot_be_selected_as_the_active_profile(): void
    {
        $user = User::factory()->create();
        $profile = $this->defaultPortfolioFor($user);
        $profile->delete();

        $this->actingAs($user)
            ->withHeader('X-Profile-Id', (string) $profile->id)
            ->getJson('/api/portfolios')
            ->assertNotFound();
    }

    public function test_foreign_portfolio_member_routes_are_not_resolved_from_a_valid_active_profile(): void
    {
        $owner = User::factory()->create();
        $ownerProfile = $this->defaultPortfolioFor($owner);
        $foreignUser = User::factory()->create();
        $foreignProfile = $this->defaultPortfolioFor($foreignUser);

        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $this->actingAs($owner)
                ->withHeader('X-Profile-Id', (string) $ownerProfile->id)
                ->json($method, '/api/portfolios/'.$foreignProfile->id, $method === 'PUT' ? ['name' => 'Forbidden'] : []);

            $response->assertNotFound();
        }

        $this->assertSame('Default', $foreignProfile->fresh()->name);
    }

    public function test_different_profile_headers_return_different_transaction_counts(): void
    {
        $user = User::query()->create([
            'name' => 'Parallel User',
            'email' => 'par-'.Str::random(8).'@example.com',
            'password' => 'password123',
        ]);
        $profileA = $this->defaultPortfolioFor($user);
        $profileB = $this->createPortfolioProfile($user, 'B', false);
        $stock = Stock::query()->create([
            'symbol' => 'PAR1',
            'exchange' => 'NSE',
            'name' => 'Parallel Stock',
            'is_active' => true,
            'is_benchmark' => false,
        ]);
        foreach ([$profileA, $profileB] as $index => $profile) {
            Transaction::query()->create([
                'profile_id' => $profile->id,
                'stock_id' => $stock->id,
                'type' => 'buy',
                'quantity' => $index + 1,
                'price' => 100,
                'fees' => 0,
                'transaction_date' => '2026-02-0'.($index + 1),
            ]);
        }
        Transaction::query()->create([
            'profile_id' => $profileB->id,
            'stock_id' => $stock->id,
            'type' => 'buy',
            'quantity' => 1,
            'price' => 50,
            'fees' => 0,
            'transaction_date' => '2026-02-10',
        ]);

        $countA = count($this->actingAs($user)->withHeader('X-Profile-Id', (string) $profileA->id)->getJson('/api/transactions?scope=all')->json('data'));
        $countB = count($this->actingAs($user)->withHeader('X-Profile-Id', (string) $profileB->id)->getJson('/api/transactions?scope=all')->json('data'));

        $this->assertSame(1, $countA);
        $this->assertSame(2, $countB);
    }
}
