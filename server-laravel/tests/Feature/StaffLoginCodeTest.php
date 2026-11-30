<?php

namespace Tests\Feature;

use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Staff sign-in needs a one-time code sent by email after the password. */
class StaffLoginCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.staff_login_code' => true]);
        Mail::fake();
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

    private function sentCode(User $user): string
    {
        $code = null;
        Mail::assertSent(LoginCodeMail::class, function (LoginCodeMail $mail) use ($user, &$code) {
            $code = $mail->code;

            return $mail->hasTo($user->email);
        });

        return $code;
    }

    public function test_staff_must_enter_the_emailed_code_which_works_once(): void
    {
        $staff = $this->makeUser('registrar');

        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])
            ->assertOk()->assertJson(['mfaRequired' => true, 'mfaMethod' => 'email']);
        $this->getJson('/api/auth/me')->assertStatus(401);

        $code = $this->sentCode($staff);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $this->postJson('/api/auth/mfa/verify', ['code' => $code])->assertOk();
        $this->getJson('/api/auth/me')->assertOk();

        // Single use: the same code can't start another session.
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/mfa/verify', ['code' => $code])->assertStatus(401);
    }

    public function test_a_wrong_code_is_refused_and_counts_as_a_failed_attempt(): void
    {
        $staff = $this->makeUser('admin');
        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])->assertOk();

        $wrong = $this->sentCode($staff) === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/mfa/verify', ['code' => $wrong])->assertStatus(401);

        $this->getJson('/api/auth/me')->assertStatus(401);
        $this->assertSame(1, $staff->fresh()->failed_login_count);
    }

    public function test_the_code_expires_after_ten_minutes(): void
    {
        $staff = $this->makeUser('staff');
        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])->assertOk();
        $code = $this->sentCode($staff);

        $this->travel(11)->minutes();
        $this->postJson('/api/auth/mfa/verify', ['code' => $code])->assertStatus(401);
    }

    public function test_resend_replaces_the_code_and_the_old_one_stops_working(): void
    {
        $staff = $this->makeUser('registrar');
        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])->assertOk();

        $this->postJson('/api/auth/mfa/resend')->assertOk();

        $codes = Mail::sent(LoginCodeMail::class)->map(fn (LoginCodeMail $m) => $m->code)->values();
        $this->assertCount(2, $codes);
        if ($codes[0] !== $codes[1]) {
            $this->postJson('/api/auth/mfa/verify', ['code' => $codes[0]])->assertStatus(401);
        }
        $this->postJson('/api/auth/mfa/verify', ['code' => $codes[1]])->assertOk();
    }

    public function test_resend_needs_a_password_verified_sign_in(): void
    {
        $this->postJson('/api/auth/mfa/resend')->assertStatus(401);
        Mail::assertNothingSent();
    }

    public function test_non_staff_are_not_sent_a_code(): void
    {
        $arbitrator = $this->makeUser('arbitrator');

        $this->postJson('/api/auth/login', ['email' => $arbitrator->email, 'password' => 'CorrectHorse1!'])
            ->assertOk()->assertJsonMissing(['mfaRequired' => true]);
        Mail::assertNothingSent();
    }
}
