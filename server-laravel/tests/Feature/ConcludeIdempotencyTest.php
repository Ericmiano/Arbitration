<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\ArbitratorScoreHistory;
use App\Models\Assignment;
use App\Models\CaseTribunal;
use App\Models\TribunalMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-10: concluding a case is atomic (case,
 * tribunal, assignments and scoring all succeed or all roll back together)
 * and idempotent (a repeat of an already-successful conclude() returns the
 * same result instead of double-scoring the arbitrator).
 */
class ConcludeIdempotencyTest extends TestCase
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

    /** @return array{0: ArbitrationCase, 1: Arbitrator} case with a constituted sole tribunal and ongoing assignment, its arbitrator */
    private function makeOngoingCaseWithTribunal(User $staff): array
    {
        $arbitratorUser = $this->makeUser('arbitrator');
        $arbitrator = Arbitrator::create([
            'user_id' => $arbitratorUser->id, 'full_name' => 'Arbitrator', 'status' => 'active', 'joined_at' => now()->subYears(2),
        ]);

        $case = ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(),
            'dispute_value' => 1000000, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);

        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'constituted']);
        TribunalMember::create([
            'tribunal_id' => $tribunal->id, 'arbitrator_id' => $arbitrator->id, 'role' => 'sole_arbitrator',
            'appointed_by' => $staff->id, 'status' => 'accepted',
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'ongoing', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);

        return [$case, $arbitrator];
    }

    public function test_concluding_a_case_scores_the_arbitrator_once(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $arbitrator] = $this->makeOngoingCaseWithTribunal($staff);

        $this->actingAs($staff)->postJson("/api/cases/{$case->id}/conclude", ['outcome' => 'award_issued'])
            ->assertStatus(200);

        $this->assertSame('concluded', $case->fresh()->status);
        $this->assertSame('completed', Assignment::where('case_id', $case->id)->value('status'));
        $this->assertSame(1, ArbitratorScoreHistory::where('case_id', $case->id)->count());
        $this->assertSame(1, $arbitrator->fresh()->cases_closed_count);
    }

    public function test_repeating_a_successful_conclude_does_not_double_score(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $arbitrator] = $this->makeOngoingCaseWithTribunal($staff);

        $first = $this->actingAs($staff)->postJson("/api/cases/{$case->id}/conclude", ['outcome' => 'award_issued'])
            ->assertStatus(200);

        $second = $this->actingAs($staff)->postJson("/api/cases/{$case->id}/conclude", ['outcome' => 'award_issued'])
            ->assertStatus(200);

        $this->assertSame($first->json('scores'), $second->json('scores'));
        $this->assertSame(1, ArbitratorScoreHistory::where('case_id', $case->id)->count());
        $this->assertSame(1, $arbitrator->fresh()->cases_closed_count);
    }

    public function test_concluded_case_scores_are_not_returned_to_an_unrelated_user(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeOngoingCaseWithTribunal($staff);
        $this->actingAs($staff)->postJson("/api/cases/{$case->id}/conclude", ['outcome' => 'award_issued'])
            ->assertStatus(200);

        $outsider = $this->makeUser('arbitrator');
        Arbitrator::create(['user_id' => $outsider->id, 'full_name' => 'Outsider', 'status' => 'active', 'joined_at' => now()]);
        // Drop the staff session from the request above before switching user.
        Auth::forgetGuards();
        $this->flushSession();

        $this->actingAs($outsider)->postJson("/api/cases/{$case->id}/conclude", ['outcome' => 'award_issued'])
            ->assertStatus(404)
            ->assertJsonMissing(['scores']);
    }

    public function test_concluding_a_case_with_no_constituted_tribunal_changes_nothing(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeOngoingCaseWithTribunal($staff);
        CaseTribunal::where('case_id', $case->id)->update(['status' => 'dissolved']);

        $this->actingAs($staff)->postJson("/api/cases/{$case->id}/conclude", ['outcome' => 'award_issued'])
            ->assertStatus(400);

        $this->assertSame('ongoing', $case->fresh()->status);
        $this->assertSame(0, ArbitratorScoreHistory::count());
    }
}
