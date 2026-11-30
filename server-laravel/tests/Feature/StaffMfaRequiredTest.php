<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Staff must enrol in two-step sign-in before anything else is reachable. */
class StaffMfaRequiredTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.staff_mfa_required' => true]);
    }

    private function makeUser(string $role): User
    {
        return User::create([
            'email' => $role.'-'.uniqid().'@test.local',
            'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public function test_staff_without_mfa_can_only_reach_setup_until_enrolled(): void
    {
        $staff = $this->makeUser('registrar');

        $this->actingAs($staff)->getJson('/api/cases')->assertStatus(403)->assertJson(['mfaSetupRequired' => true]);
        $this->actingAs($staff)->getJson('/api/auth/me')->assertOk()->assertJson(['mfaSetupRequired' => true]);

        $secret = $this->actingAs($staff)->postJson('/api/auth/mfa/setup')->assertOk()->json('secret');
        $this->actingAs($staff)->postJson('/api/auth/mfa/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk();

        $this->actingAs($staff->fresh())->getJson('/api/cases')->assertOk();
        $this->actingAs($staff->fresh())->getJson('/api/auth/me')->assertJson(['mfaSetupRequired' => false]);
    }

    public function test_staff_cannot_switch_mfa_off(): void
    {
        $staff = $this->makeUser('admin');
        $staff->update(['mfa_enabled' => true, 'mfa_secret' => (new Google2FA)->generateSecretKey()]);

        $this->actingAs($staff)->postJson('/api/auth/mfa/disable', ['currentPassword' => 'CorrectHorse1!'])->assertStatus(400);
        $this->assertTrue($staff->fresh()->mfa_enabled);
    }
}
