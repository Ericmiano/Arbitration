<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Contract;
use App\Models\Party;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** AAK Arbitration System Audit, A-09: case intake validates its relationships and never leaves a partial record behind. */
class CaseIntakeTest extends TestCase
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

    private function makeParty(string $name): Party
    {
        return Party::create(['type' => 'individual', 'full_name' => $name]);
    }

    private function basePayload(array $overrides = []): array
    {
        $claimant = $this->makeParty('Claimant Co');
        $respondent = $this->makeParty('Respondent Co');

        return array_merge([
            'disputeValue' => 1000000,
            'currency' => 'KES',
            'category' => 'construction',
            'description' => 'test dispute',
            'basis' => 'mutual_agreement',
            'parties' => [
                ['partyId' => $claimant->id, 'role' => 'claimant'],
                ['partyId' => $respondent->id, 'role' => 'respondent'],
            ],
        ], $overrides);
    }

    public function test_a_valid_intake_creates_the_case_and_its_parties(): void
    {
        $staff = $this->makeUser();

        $response = $this->actingAs($staff)->postJson('/api/cases', $this->basePayload())->assertStatus(201);

        $case = ArbitrationCase::find($response->json('id') ?? ArbitrationCase::latest('id')->value('id'));
        $this->assertNotNull($case);
        $this->assertCount(2, $case->parties);
    }

    public function test_a_duplicate_party_id_is_rejected(): void
    {
        $staff = $this->makeUser();
        $party = $this->makeParty('Only Co');

        $before = ArbitrationCase::count();
        $this->actingAs($staff)->postJson('/api/cases', $this->basePayload([
            'parties' => [
                ['partyId' => $party->id, 'role' => 'claimant'],
                ['partyId' => $party->id, 'role' => 'respondent'],
            ],
        ]))->assertStatus(400);

        $this->assertSame($before, ArbitrationCase::count());
    }

    public function test_two_claimants_and_no_respondent_is_rejected(): void
    {
        $staff = $this->makeUser();
        $a = $this->makeParty('Claimant A');
        $b = $this->makeParty('Claimant B');

        $before = ArbitrationCase::count();
        $this->actingAs($staff)->postJson('/api/cases', $this->basePayload([
            'parties' => [
                ['partyId' => $a->id, 'role' => 'claimant'],
                ['partyId' => $b->id, 'role' => 'claimant'],
            ],
        ]))->assertStatus(400);

        $this->assertSame($before, ArbitrationCase::count());
    }

    public function test_multiple_claimants_and_respondents_are_allowed(): void
    {
        $staff = $this->makeUser();
        $c1 = $this->makeParty('Claimant A');
        $c2 = $this->makeParty('Claimant B');
        $r1 = $this->makeParty('Respondent A');

        $this->actingAs($staff)->postJson('/api/cases', $this->basePayload([
            'parties' => [
                ['partyId' => $c1->id, 'role' => 'claimant'],
                ['partyId' => $c2->id, 'role' => 'claimant'],
                ['partyId' => $r1->id, 'role' => 'respondent'],
            ],
        ]))->assertStatus(201);
    }

    public function test_a_nonexistent_party_id_is_rejected_and_creates_nothing(): void
    {
        $staff = $this->makeUser();
        $claimant = $this->makeParty('Claimant Co');

        $before = ArbitrationCase::count();
        $this->actingAs($staff)->postJson('/api/cases', $this->basePayload([
            'parties' => [
                ['partyId' => $claimant->id, 'role' => 'claimant'],
                ['partyId' => 999999, 'role' => 'respondent'],
            ],
        ]))->assertStatus(400);

        $this->assertSame($before, ArbitrationCase::count());
    }

    public function test_a_contract_not_belonging_to_the_selected_project_is_rejected(): void
    {
        $staff = $this->makeUser();
        $projectA = Project::create(['name' => 'Project A']);
        $projectB = Project::create(['name' => 'Project B']);
        $contract = Contract::create(['project_id' => $projectB->id, 'has_arbitration_clause' => true]);

        $this->actingAs($staff)->postJson('/api/cases', $this->basePayload([
            'basis' => 'contractual_clause',
            'projectId' => $projectA->id,
            'contractId' => $contract->id,
        ]))->assertStatus(400);
    }

    public function test_a_contract_matching_its_project_is_accepted(): void
    {
        $staff = $this->makeUser();
        $project = Project::create(['name' => 'Project A']);
        $contract = Contract::create(['project_id' => $project->id, 'has_arbitration_clause' => true]);

        $this->actingAs($staff)->postJson('/api/cases', $this->basePayload([
            'basis' => 'contractual_clause',
            'projectId' => $project->id,
            'contractId' => $contract->id,
        ]))->assertStatus(201);
    }
}
