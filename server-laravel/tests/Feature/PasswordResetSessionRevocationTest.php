<?php

namespace Tests\Feature;

use App\Models\PasswordResetToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-11: a reset token is single-use even
 * under a race, and every session that existed before a password change -
 * not just the one that made it - stops working on its next request.
 */
class PasswordResetSessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'email' => 'user-'.uniqid().'@test.local',
            'password_hash' => Hash::make('OldPassword1!'),
            'role' => 'staff',
            'status' => 'active',
        ]);
    }

    private function makeResetToken(User $user): string
    {
        $token = Str::random(64);
        PasswordResetToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    public function test_a_used_reset_token_cannot_be_reused(): void
    {
        $user = $this->makeUser();
        $token = $this->makeResetToken($user);

        $this->postJson('/api/auth/reset-password', ['token' => $token, 'newPassword' => 'FirstNewPass1!'])
            ->assertStatus(200);

        $this->postJson('/api/auth/reset-password', ['token' => $token, 'newPassword' => 'SecondNewPass1!'])
            ->assertStatus(400);

        $this->assertTrue(Hash::check('FirstNewPass1!', $user->fresh()->password_hash));
    }

    public function test_a_session_established_before_a_password_reset_stops_working_on_its_next_request(): void
    {
        $user = $this->makeUser();

        // A real login (not actingAs) so the session actually carries the
        // pwd_changed_at marker EnsureAuthenticated compares against.
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'OldPassword1!'])
            ->assertStatus(200);
        $this->getJson('/api/auth/me')->assertStatus(200);

        $token = $this->makeResetToken($user);
        $this->postJson('/api/auth/reset-password', ['token' => $token, 'newPassword' => 'BrandNewPass1!'])
            ->assertStatus(200);

        // A real request re-resolves Auth::user() from scratch every time;
        // this test's single PHP process otherwise keeps the guard's cached
        // (now-stale) user object across these simulated requests.
        Auth::forgetGuards();

        // Same (now stale) session cookie, reused automatically by the test client.
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_a_session_whose_marker_predates_the_current_password_change_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'OldPassword1!'])
            ->assertStatus(200);
        $this->getJson('/api/auth/me')->assertStatus(200);

        // Represents a password change made from any other session/device -
        // same effect as changePassword()/resetPassword() updating this
        // column, without needing a second real concurrent login in this
        // single-client test harness.
        $user->update(['password_changed_at' => now()]);
        Auth::forgetGuards();

        // This session's cookie still carries the marker from before that
        // update - EnsureAuthenticated must now reject it.
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_the_session_that_changed_its_own_password_keeps_working(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/auth/change-password', [
            'currentPassword' => 'OldPassword1!',
            'newPassword' => 'BrandNewPass1!',
        ])->assertStatus(200);

        $this->getJson('/api/auth/me')->assertStatus(200);
    }
}
