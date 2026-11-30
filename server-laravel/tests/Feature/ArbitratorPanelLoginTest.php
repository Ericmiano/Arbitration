<?php

namespace Tests\Feature;

use App\Models\Arbitrator;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Removing an arbitrator from the panel disables their login; re-adding restores it. */
class ArbitratorPanelLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_status_controls_sign_in(): void
    {
        $user = User::create([
            'email' => 'arb-'.uniqid().'@test.local',
            'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => 'arbitrator',
            'status' => 'active',
        ]);
        $arbitrator = Arbitrator::create(['user_id' => $user->id, 'full_name' => 'Panel Member', 'status' => 'active', 'joined_at' => now()]);
        $login = fn () => $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!']);

        $arbitrator->update(['status' => 'inactive']);
        $this->assertSame('inactive', $user->fresh()->status);
        $login()->assertStatus(403);

        $arbitrator->update(['status' => 'active']);
        $this->assertSame('active', $user->fresh()->status);
        $login()->assertStatus(200);
    }

    public function test_the_arbitrator_list_shows_only_the_active_panel_by_default(): void
    {
        $staff = User::create(['email' => 'staff@test.local', 'password_hash' => Hash::make('x'), 'role' => 'staff', 'status' => 'active']);
        foreach (['On Panel' => 'active', 'Off Panel' => 'inactive'] as $name => $status) {
            $u = User::create(['email' => uniqid().'@test.local', 'password_hash' => Hash::make('x'), 'role' => 'arbitrator', 'status' => 'active']);
            Arbitrator::create(['user_id' => $u->id, 'full_name' => $name, 'status' => $status, 'joined_at' => now()]);
        }

        $names = collect($this->actingAs($staff)->getJson('/api/arbitrators')->assertOk()->json())->pluck('full_name');
        $this->assertEquals(['On Panel'], $names->all());

        $this->actingAs($staff)->getJson('/api/arbitrators?status=inactive')->assertOk()->assertJsonPath('0.full_name', 'Off Panel');
    }
}
