<?php

namespace Tests\Feature;

use App\Models\Arbitrator;
use App\Models\ArbitrationCase;
use App\Models\ArbitratorScoreHistory;
use App\Models\Assignment;
use App\Models\CaseTribunal;
use App\Models\TribunalMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-18: a recusal doesn't count against
 * workload, and an award challenge only affects score once it's actually
 * upheld - not from the moment it's filed.
 */
class ScoringFairnessTest extends TestCase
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
            'user_id' => $user->id, 'full_name' => 'Arbitrator', 'status' => 'active', 'joined_at' => now()->subYears(2),
        ]);
    }

    private function makeCase(User $staff): ArbitrationCase
    {
        return ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(),
            'dispute_value' => 1000000, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);
    }

    public function test_a_recused_assignment_does_not_count_against_workload(): void
    {
        $staff = $this->makeUser('staff');
        $arbitrator = $this->makeArbitrator();

        // One completed case, one recused case - if recusal counted against
        // workload, that would be 1/2 = 50; since it's excluded entirely,
        // the single completed case is 100% of what's counted.
        $completedCase = $this->makeCase($staff);
        Assignment::create([
            'case_id' => $completedCase->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'completed', 'assigned_at' => now()->subMonth(), 'completed_at' => now(), 'due_date' => now()->addMonth(),
        ]);
        $completedCase->update(['status' => 'concluded', 'outcome' => 'settled']);

        $recusedCase = $this->makeCase($staff);
        Assignment::create([
            'case_id' => $recusedCase->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'recused', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);

        $result = \App\Services\ScoringService::recalculate($arbitrator->id, $completedCase->id);

        $this->assertEquals(100.0, $result['workloadScore']);
    }

    public function test_a_withdrawn_assignment_still_counts_against_workload(): void
    {
        $staff = $this->makeUser('staff');
        $arbitrator = $this->makeArbitrator();

        $completedCase = $this->makeCase($staff);
        Assignment::create([
            'case_id' => $completedCase->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'completed', 'assigned_at' => now()->subMonth(), 'completed_at' => now(), 'due_date' => now()->addMonth(),
        ]);
        $completedCase->update(['status' => 'concluded', 'outcome' => 'settled']);

        $withdrawnCase = $this->makeCase($staff);
        Assignment::create([
            'case_id' => $withdrawnCase->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'withdrawn', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);

        $result = \App\Services\ScoringService::recalculate($arbitrator->id, $completedCase->id);

        $this->assertSame(50.0, $result['workloadScore']);
    }

    public function test_withdraw_member_endpoint_records_recused_distinctly_from_withdrawn(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'constituted']);
        $member = TribunalMember::create([
            'tribunal_id' => $tribunal->id, 'arbitrator_id' => $arbitrator->id, 'role' => 'sole_arbitrator',
            'appointed_by' => $staff->id, 'status' => 'accepted',
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'ongoing', 'assigned_at' => now(), 'due_date' => now()->addMonth(),
        ]);

        $this->actingAs($staff)->postJson("/api/tribunals/{$tribunal->id}/members/{$member->id}/withdraw", [
            'reason' => 'Discovered a prior engagement with one party',
            'status' => 'recused',
        ])->assertStatus(200);

        $this->assertSame('recused', Assignment::where('case_id', $case->id)->value('status'));
    }

    public function test_an_unresolved_award_challenge_does_not_penalize_the_score(): void
    {
        $staff = $this->makeUser('staff');
        $arbitrator = $this->makeArbitrator();
        $case = $this->makeCase($staff);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'completed', 'assigned_at' => now()->subMonth(), 'completed_at' => now(), 'due_date' => now()->addMonth(),
        ]);
        $case->update(['status' => 'concluded', 'outcome' => 'award_issued', 'award_challenged' => true, 'award_challenge_resolution' => 'pending']);

        $result = \App\Services\ScoringService::recalculate($arbitrator->id, $case->id);

        $this->assertSame(100.0, $result['outcomeScore']);
    }

    public function test_recording_an_upheld_challenge_corrects_the_already_recorded_score(): void
    {
        $staff = $this->makeUser('staff');
        $registrar = $this->makeUser('registrar');
        $arbitrator = $this->makeArbitrator();
        $case = $this->makeCase($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'constituted']);
        TribunalMember::create([
            'tribunal_id' => $tribunal->id, 'arbitrator_id' => $arbitrator->id, 'role' => 'sole_arbitrator',
            'appointed_by' => $staff->id, 'status' => 'accepted',
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'ongoing', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);

        // Real logins throughout, not actingAs() - switching actingAs()
        // (or mixing it with a later real login for a different user)
        // doesn't reliably carry through for a subsequent request in this
        // harness, even with Auth::forgetGuards() in between.
        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->postJson("/api/cases/{$case->id}/conclude", [
            'outcome' => 'award_issued',
            'awardChallenged' => true,
        ])->assertStatus(200);

        $this->assertSame(100.0, (float) ArbitratorScoreHistory::where('case_id', $case->id)->value('outcome_component'));

        // Resolving a challenge is admin/registrar only, not staff (RBAC
        // audit follow-up).
        $this->postJson('/api/auth/logout')->assertStatus(200);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $registrar->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->patchJson("/api/cases/{$case->id}/award-challenge", ['resolution' => 'upheld'])
            ->assertStatus(200);

        $this->assertSame(40.0, (float) ArbitratorScoreHistory::where('case_id', $case->id)->value('outcome_component'));
        // Only one history row for this case - a correction, not a second scoring event.
        $this->assertSame(1, ArbitratorScoreHistory::where('case_id', $case->id)->count());
    }

    public function test_recording_a_dismissed_challenge_leaves_the_score_unpenalized(): void
    {
        $staff = $this->makeUser('staff');
        $registrar = $this->makeUser('registrar');
        $arbitrator = $this->makeArbitrator();
        $case = $this->makeCase($staff);
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'constituted']);
        TribunalMember::create([
            'tribunal_id' => $tribunal->id, 'arbitrator_id' => $arbitrator->id, 'role' => 'sole_arbitrator',
            'appointed_by' => $staff->id, 'status' => 'accepted',
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'ongoing', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);
        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->postJson("/api/cases/{$case->id}/conclude", [
            'outcome' => 'award_issued',
            'awardChallenged' => true,
        ])->assertStatus(200);

        $this->postJson('/api/auth/logout')->assertStatus(200);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $registrar->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->patchJson("/api/cases/{$case->id}/award-challenge", ['resolution' => 'dismissed'])
            ->assertStatus(200);

        $this->assertSame(100.0, (float) ArbitratorScoreHistory::where('case_id', $case->id)->value('outcome_component'));
    }

    public function test_an_arbitrator_cannot_record_a_challenge_resolution(): void
    {
        $staff = $this->makeUser('staff');
        $arbitrator = $this->makeArbitrator();
        $case = $this->makeCase($staff);
        $case->update(['status' => 'concluded', 'outcome' => 'award_issued', 'award_challenged' => true, 'award_challenge_resolution' => 'pending']);

        $this->actingAs($arbitrator->user)
            ->patchJson("/api/cases/{$case->id}/award-challenge", ['resolution' => 'upheld'])
            ->assertStatus(403);
    }

    /** RBAC audit follow-up: resolving a challenge is admin/registrar only now, not general staff. */
    public function test_plain_staff_cannot_record_a_challenge_resolution(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $case->update(['status' => 'concluded', 'outcome' => 'award_issued', 'award_challenged' => true, 'award_challenge_resolution' => 'pending']);

        $this->actingAs($staff)
            ->patchJson("/api/cases/{$case->id}/award-challenge", ['resolution' => 'upheld'])
            ->assertStatus(403);
    }
}
