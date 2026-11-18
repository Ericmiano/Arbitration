<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\Assignment;
use App\Models\CaseParty;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * GET /arbitrators/eligible ranks by matchScore (experience + case
 * frequency + time since last case), and a case's own party gets only the
 * fields needed to choose - no contact details, scores or other cases.
 */
class ArbitratorRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private ArbitrationCase $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = $this->makeUser('staff');
        $this->case = ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(), 'dispute_value' => 1000000, 'currency' => 'KES',
            'category' => 'construction', 'description' => 'd', 'basis' => 'contractual_clause',
            'sla_tier' => 'standard', 'status' => 'pending_assignment', 'created_by' => $this->staff->id,
        ]);
    }

    private function makeUser(string $role): User
    {
        return User::create([
            'email' => $role.'-'.uniqid().'@test.local', 'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => $role, 'status' => 'active',
        ]);
    }

    private function makeArbitrator(string $name, int $fieldYears, int $panelYears, int $recentCases): Arbitrator
    {
        $arbitrator = Arbitrator::create([
            'user_id' => $this->makeUser('arbitrator')->id, 'full_name' => $name, 'status' => 'active',
            'years_of_practice' => $fieldYears, 'joined_at' => now()->subYears($panelYears)->subDay(),
            'phone' => '+254700000000',
        ]);
        for ($i = 0; $i < $recentCases; $i++) {
            Assignment::create([
                'case_id' => $this->case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $this->staff->id,
                'status' => 'completed', 'assigned_at' => now()->subMonths($i + 1), 'due_date' => now(),
            ]);
        }

        return $arbitrator;
    }

    public function test_an_idle_experienced_arbitrator_outranks_a_busy_one_and_a_junior_one(): void
    {
        $this->makeArbitrator('Busy Senior', 30, 20, 4);
        $this->makeArbitrator('Idle Junior', 3, 1, 0);
        $this->makeArbitrator('Idle Senior', 30, 20, 0);

        $rows = $this->actingAs($this->staff)->getJson("/api/arbitrators/eligible?caseId={$this->case->id}")
            ->assertStatus(200)->json();

        $this->assertSame(['Idle Senior', 'Idle Junior', 'Busy Senior'], array_column($rows, 'full_name'));
        $this->assertSame(100, $rows[0]['matchScore']);
    }

    public function test_a_linked_party_sees_only_the_fields_needed_to_choose(): void
    {
        $this->makeArbitrator('Arb', 10, 5, 1);
        $partyUser = $this->makeUser('party');
        $party = Party::create(['user_id' => $partyUser->id, 'type' => 'individual', 'full_name' => 'Claimant']);
        CaseParty::create(['case_id' => $this->case->id, 'party_id' => $party->id, 'role' => 'claimant']);

        $row = $this->actingAs($partyUser)->getJson("/api/arbitrators/eligible?caseId={$this->case->id}")
            ->assertStatus(200)->json(0);

        $this->assertSame('Arb', $row['full_name']);
        foreach (['phone', 'bio', 'score', 'user_id', 'priorEngagementFlags', 'lastAssignedAt', 'recent_case_count'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $row);
        }
    }
}
