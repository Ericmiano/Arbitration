<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Recommend-only mode: out-of-scope features are switched off and only staff can sign in. */
class RecommendOnlyModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.recommend_only' => true]);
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

    public function test_only_staff_can_sign_in(): void
    {
        foreach (['arbitrator', 'party'] as $role) {
            $this->postJson('/api/auth/login', ['email' => $this->makeUser($role)->email, 'password' => 'CorrectHorse1!'])
                ->assertStatus(403);
        }

        $this->postJson('/api/auth/login', ['email' => $this->makeUser('registrar')->email, 'password' => 'CorrectHorse1!'])
            ->assertStatus(200);
    }

    public function test_an_existing_non_staff_session_is_ended(): void
    {
        $this->actingAs($this->makeUser('arbitrator'))->getJson('/api/cases')->assertStatus(401);
    }

    public function test_out_of_scope_features_are_switched_off_even_for_staff(): void
    {
        $staff = $this->makeUser('admin');

        foreach (['/api/documents', '/api/hearings', '/api/cases/1/filings', '/api/cases/1/deadlines', '/api/cases/1/updates'] as $path) {
            $this->actingAs($staff)->getJson($path)->assertStatus(404);
        }
        $this->actingAs($staff)->postJson('/api/cases/1/conclude', ['outcome' => 'settled'])->assertStatus(404);

        // In scope: still served.
        $this->actingAs($staff)->getJson('/api/cases')->assertOk();
        $this->actingAs($staff)->getJson('/api/arbitrators')->assertOk();
        $this->actingAs($staff)->getJson('/api/reports/overview')->assertOk();
    }
}
