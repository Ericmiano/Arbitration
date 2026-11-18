<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\Assignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * CaseController::export() moved from a single ->get() (the whole register
 * loaded into memory at once) to ->lazy() chunked streaming, with a leaner
 * eager-load than withCaseSummary() since the CSV only ever reads the
 * current arbitrator - this is a straight behavioral regression test, not
 * tied to a specific audit finding.
 */
class CaseExportTest extends TestCase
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

    private function makeCase(User $staff, string $caseNumber): ArbitrationCase
    {
        return ArbitrationCase::create([
            'case_number' => $caseNumber,
            'dispute_value' => 1000000, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);
    }

    public function test_export_returns_a_csv_with_the_current_arbitrator_and_not_a_withdrawn_one(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff, 'AAK/TEST/'.uniqid());

        $withdrawnUser = $this->makeUser('arbitrator');
        $withdrawn = Arbitrator::create([
            'user_id' => $withdrawnUser->id, 'full_name' => 'Withdrawn Arb', 'status' => 'active', 'joined_at' => now()->subYear(),
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $withdrawn->id, 'assigned_by' => $staff->id,
            'status' => 'withdrawn', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);

        $currentUser = $this->makeUser('arbitrator');
        $current = Arbitrator::create([
            'user_id' => $currentUser->id, 'full_name' => 'Current Arb', 'status' => 'active', 'joined_at' => now()->subYear(),
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $current->id, 'assigned_by' => $staff->id,
            'status' => 'ongoing', 'assigned_at' => now(), 'due_date' => now()->addMonth(),
        ]);

        $response = $this->actingAs($staff)->get('/api/cases/export')->assertStatus(200);
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();
        $this->assertStringContainsString($case->case_number, $csv);
        $this->assertStringContainsString('Current Arb', $csv);
        $this->assertStringNotContainsString('Withdrawn Arb', $csv);
    }

    public function test_export_is_forbidden_for_a_party(): void
    {
        $party = $this->makeUser('party');

        $this->actingAs($party)->get('/api/cases/export')->assertStatus(403);
    }
}
