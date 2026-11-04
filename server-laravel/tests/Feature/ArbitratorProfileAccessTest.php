<?php

namespace Tests\Feature;

use App\Models\Arbitrator;
use App\Models\ArbitrationCase;
use App\Models\CaseTribunal;
use App\Models\TribunalMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * RBAC audit follow-up: GET /arbitrators/:id used to be role:admin,registrar,staff
 * only, which 403'd an arbitrator clicking their own or a fellow tribunal
 * member's profile from a shared case (CaseDetail.tsx links there for
 * both). Now scoped in the controller instead: staff always see it, an
 * arbitrator sees their own profile or a seatmate's - not the whole panel
 * directory, which stays staff-only via the separate GET /arbitrators list.
 */
class ArbitratorProfileAccessTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role): User
    {
        return User::create([
            'email' => strtolower($role).'-'.uniqid().'@test.local',
            'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function makeArbitrator(): Arbitrator
    {
        $user = $this->makeUser('arbitrator');

        return Arbitrator::create([
            'user_id' => $user->id, 'full_name' => 'Arb', 'status' => 'active', 'joined_at' => now()->subYear(),
        ]);
    }

    public function test_staff_can_view_any_arbitrator_profile(): void
    {
        $staff = $this->makeUser('staff');
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($staff)->getJson("/api/arbitrators/{$arbitrator->id}")->assertStatus(200);
    }

    public function test_an_arbitrator_can_view_their_own_profile(): void
    {
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($arbitrator->user)->getJson("/api/arbitrators/{$arbitrator->id}")->assertStatus(200);
    }

    public function test_an_arbitrator_can_view_a_fellow_tribunal_members_profile(): void
    {
        $staff = $this->makeUser('staff');
        $viewer = $this->makeArbitrator();
        $seatmate = $this->makeArbitrator();
        $case = ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(), 'dispute_value' => 1000000, 'currency' => 'KES',
            'category' => 'construction', 'description' => 'd', 'basis' => 'contractual_clause',
            'sla_tier' => 'standard', 'status' => 'ongoing', 'created_by' => $staff->id,
        ]);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'panel', 'status' => 'constituted']);
        TribunalMember::create(['tribunal_id' => $tribunal->id, 'arbitrator_id' => $viewer->id, 'role' => 'co_arbitrator', 'appointed_by' => $staff->id, 'status' => 'accepted']);
        TribunalMember::create(['tribunal_id' => $tribunal->id, 'arbitrator_id' => $seatmate->id, 'role' => 'chairperson', 'appointed_by' => $staff->id, 'status' => 'accepted']);

        $this->actingAs($viewer->user)->getJson("/api/arbitrators/{$seatmate->id}")->assertStatus(200);
    }

    public function test_an_arbitrator_cannot_view_an_unrelated_arbitrators_profile(): void
    {
        $viewer = $this->makeArbitrator();
        $unrelated = $this->makeArbitrator();

        $this->actingAs($viewer->user)->getJson("/api/arbitrators/{$unrelated->id}")->assertStatus(403);
    }

    public function test_a_party_cannot_view_an_arbitrators_profile(): void
    {
        $party = $this->makeUser('party');
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($party)->getJson("/api/arbitrators/{$arbitrator->id}")->assertStatus(403);
    }
}
