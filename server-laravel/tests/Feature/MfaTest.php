<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** AAK Arbitration System Audit, A-16: MFA enrollment and the login-time challenge it enables. */
class MfaTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'email' => 'user-'.uniqid().'@test.local',
            'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => 'staff',
            'status' => 'active',
        ]);
    }

    private function totpFor(string $secret): string
    {
        return (new Google2FA)->getCurrentOtp($secret);
    }

    public function test_setup_generates_a_secret_without_enabling_mfa_yet(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);

        $this->assertNotEmpty($response->json('secret'));
        $this->assertStringContainsString('otpauth://totp/', $response->json('otpAuthUri'));
        $this->assertFalse($user->fresh()->mfa_enabled);
    }

    public function test_confirm_with_the_right_code_enables_mfa_and_returns_recovery_codes(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');

        $response = $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])
            ->assertStatus(200);

        $this->assertTrue($user->fresh()->mfa_enabled);
        $this->assertCount(8, $response->json('recoveryCodes'));
        // Only hashes are stored, never the plaintext codes just returned.
        $this->assertNotContains($response->json('recoveryCodes')[0], $user->fresh()->mfa_recovery_codes);
    }

    public function test_confirm_with_the_wrong_code_does_not_enable_mfa(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);

        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => '000000'])->assertStatus(400);

        $this->assertFalse($user->fresh()->mfa_enabled);
    }

    public function test_login_with_mfa_enabled_requires_a_second_step(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');
        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])->assertStatus(200);

        // actingAs() above leaves the guard's cached user in place for the
        // rest of the test unless explicitly cleared - without this, the
        // /auth/me "not signed in yet" checks below would pass only because
        // of that stale state, not because the real login flow is correct.
        Auth::forgetGuards();

        $login = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])
            ->assertStatus(200);
        $this->assertTrue($login->json('mfaRequired'));

        // Not actually signed in yet.
        $this->getJson('/api/auth/me')->assertStatus(401);

        $this->postJson('/api/auth/mfa/verify', ['code' => $this->totpFor($secret)])->assertStatus(200);
        $this->getJson('/api/auth/me')->assertStatus(200);
    }

    public function test_login_without_mfa_enabled_is_unaffected(): void
    {
        $user = $this->makeUser();

        $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])
            ->assertStatus(200);

        $this->assertArrayNotHasKey('mfaRequired', $response->json());
        $this->getJson('/api/auth/me')->assertStatus(200);
    }

    public function test_a_wrong_mfa_code_is_rejected_and_does_not_sign_in(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');
        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])->assertStatus(200);
        Auth::forgetGuards();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->postJson('/api/auth/mfa/verify', ['code' => '000000'])->assertStatus(401);
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_a_recovery_code_can_be_used_instead_of_a_totp_code_and_is_single_use(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');
        $confirm = $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])->assertStatus(200);
        $recoveryCode = $confirm->json('recoveryCodes')[0];

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->postJson('/api/auth/mfa/verify', ['code' => $recoveryCode])->assertStatus(200);
        $this->getJson('/api/auth/me')->assertStatus(200);

        // The same code cannot be used a second time.
        $this->postJson('/api/auth/logout')->assertStatus(200);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->postJson('/api/auth/mfa/verify', ['code' => $recoveryCode])->assertStatus(401);
    }

    public function test_five_failed_mfa_attempts_lock_the_account(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');
        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])->assertStatus(200);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/mfa/verify', ['code' => '000000']);
        }

        $this->assertNotNull($user->fresh()->locked_until);
    }

    public function test_re_entering_the_password_does_not_reset_failed_mfa_attempts(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($setup->json('secret'))])->assertStatus(200);
        Auth::forgetGuards();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/mfa/verify', ['code' => '000000'])->assertStatus(401);
        }
        // Starting over with the known password must not wipe those 4 guesses.
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->postJson('/api/auth/mfa/verify', ['code' => '000000'])->assertStatus(401);

        $this->assertNotNull($user->fresh()->locked_until);
    }

    public function test_disabling_mfa_requires_the_current_password(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');
        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])->assertStatus(200);

        $this->actingAs($user)->postJson('/api/auth/mfa/disable', ['currentPassword' => 'wrong'])->assertStatus(401);
        $this->assertTrue($user->fresh()->mfa_enabled);

        $this->actingAs($user)->postJson('/api/auth/mfa/disable', ['currentPassword' => 'CorrectHorse1!'])->assertStatus(200);
        $this->assertFalse($user->fresh()->mfa_enabled);
        $this->assertNull($user->fresh()->mfa_secret);
    }

    public function test_setup_is_rejected_when_mfa_is_already_enabled(): void
    {
        $user = $this->makeUser();
        $setup = $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(200);
        $secret = $setup->json('secret');
        $this->actingAs($user)->postJson('/api/auth/mfa/confirm', ['code' => $this->totpFor($secret)])->assertStatus(200);

        $this->actingAs($user)->postJson('/api/auth/mfa/setup')->assertStatus(400);
    }
}
