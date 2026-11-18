<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\CaseParty;
use App\Models\CaseTribunal;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-05 (interim fix): a party may nominate
 * only a co-arbitrator seat. The sole arbitrator or chair decides the whole
 * tribunal, so only staff can fill those seats until a full
 * joint-agreement/appointing-authority workflow exists.
 */
class TribunalSeatAuthorityTest extends TestCase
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
            'user_id' => $user->id, 'full_name' => 'Arbitrator '.uniqid(),
            'status' => 'active', 'joined_at' => now()->subYears(2),
        ]);
    }

    /** @return array{0: ArbitrationCase, 1: Party} case, claimant party (linked to its own user) */
    private function makeCaseAwaitingAssignment(User $staff): array
    {
        $claimantUser = $this->makeUser('party');
        $claimant = Party::create(['user_id' => $claimantUser->id, 'type' => 'individual', 'full_name' => 'Claimant Co']);
        $respondent = Party::create(['type' => 'individual', 'full_name' => 'Respondent Co']);

        $case = ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(),
            'dispute_value' => 1000000,
            'currency' => 'KES',
            'category' => 'construction',
            'description' => 'test dispute',
            'basis' => 'contractual_clause',
            'sla_tier' => 'standard',
            'status' => 'pending_assignment',
            'created_by' => $staff->id,
        ]);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $claimant->id, 'role' => 'claimant']);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $respondent->id, 'role' => 'respondent']);

        return [$case, $claimant];
    }

    public function test_a_party_can_nominate_a_co_arbitrator_seat(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseAwaitingAssignment($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'panel', 'status' => 'forming']);
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($claimant->user)
            ->postJson("/api/tribunals/{$tribunal->id}/members", ['arbitratorId' => $arbitrator->id, 'role' => 'co_arbitrator'])
            ->assertStatus(201);
    }

    public function test_a_party_cannot_nominate_the_chairperson_seat(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseAwaitingAssignment($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'panel', 'status' => 'forming']);
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($claimant->user)
            ->postJson("/api/tribunals/{$tribunal->id}/members", ['arbitratorId' => $arbitrator->id, 'role' => 'chairperson'])
            ->assertStatus(403);
    }

    public function test_a_party_cannot_nominate_a_sole_arbitrator(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseAwaitingAssignment($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'forming']);
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($claimant->user)
            ->postJson("/api/tribunals/{$tribunal->id}/members", ['arbitratorId' => $arbitrator->id])
            ->assertStatus(403);
    }

    public function test_staff_can_nominate_the_sole_arbitrator(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeCaseAwaitingAssignment($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'forming']);
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($staff)
            ->postJson("/api/tribunals/{$tribunal->id}/members", ['arbitratorId' => $arbitrator->id])
            ->assertStatus(201);
    }

    public function test_staff_can_nominate_the_chairperson(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeCaseAwaitingAssignment($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'panel', 'status' => 'forming']);
        $arbitrator = $this->makeArbitrator();

        $this->actingAs($staff)
            ->postJson("/api/tribunals/{$tribunal->id}/members", ['arbitratorId' => $arbitrator->id, 'role' => 'chairperson'])
            ->assertStatus(201);
    }
}
