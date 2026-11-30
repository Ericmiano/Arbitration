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
}
