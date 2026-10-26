<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-06: a session created before suspension
 * must stop working on the very next request, not just at the next login.
 */
class AccountSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'staff'): User
    {
        return User::create([
            'email' => strtolower($role).'-'.uniqid().'@test.local',
            'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public function test_an_active_session_keeps_working(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->getJson('/api/auth/me')->assertStatus(200);
    }

    public function test_suspending_a_user_mid_session_rejects_their_very_next_request(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->getJson('/api/auth/me')->assertStatus(200);

        $user->update(['status' => 'suspended']);

        $this->getJson('/api/auth/me')->assertStatus(401);
        $this->getJson('/api/cases')->assertStatus(401);
    }

    public function test_deactivating_a_user_mid_session_rejects_their_very_next_request(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->getJson('/api/auth/me')->assertStatus(200);

        $user->update(['status' => 'inactive']);

        $this->getJson('/api/auth/me')->assertStatus(401);
    }
}
