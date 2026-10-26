<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\CaseParty;
use App\Models\Deadline;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-02: completing/waiving/cancelling a
 * deadline must be restricted to the actor it actually tracks an
 * obligation for (or staff) - general case access is not enough.
 */
class DeadlineAuthorizationTest extends TestCase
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

    /** @return array{0: ArbitrationCase, 1: Party, 2: Party} case, claimant party, respondent party */
    private function makeCaseWithTwoParties(User $staff): array
    {
        $claimantUser = $this->makeUser('party');
        $respondentUser = $this->makeUser('party');
        $claimant = Party::create(['user_id' => $claimantUser->id, 'type' => 'individual', 'full_name' => 'Claimant Co']);
        $respondent = Party::create(['user_id' => $respondentUser->id, 'type' => 'individual', 'full_name' => 'Respondent Co']);

        $case = ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(),
            'dispute_value' => 1000000,
            'currency' => 'KES',
            'category' => 'construction',
            'description' => 'test dispute',
            'basis' => 'contractual_clause',
            'sla_tier' => 'standard',
            'status' => 'ongoing',
            'created_by' => $staff->id,
        ]);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $claimant->id, 'role' => 'claimant']);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $respondent->id, 'role' => 'respondent']);

        return [$case, $claimant, $respondent];
    }

    public function test_the_accountable_party_can_complete_their_own_deadline(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'deadline_type' => 'evidence_due',
            'title' => 'Submit evidence', 'due_at' => now()->addDays(7), 'created_by' => $staff->id,
        ]);

        $this->actingAs($claimant->user)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'completed'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'completed');
    }

    public function test_the_other_party_cannot_complete_a_deadline_that_is_not_theirs(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant, $respondent] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'deadline_type' => 'evidence_due',
            'title' => 'Submit evidence', 'due_at' => now()->addDays(7), 'created_by' => $staff->id,
        ]);

        $this->actingAs($respondent->user)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'completed'])
            ->assertStatus(403);

        $this->assertSame('pending', $deadline->fresh()->status);
    }

    public function test_a_party_cannot_waive_their_own_deadline(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'deadline_type' => 'evidence_due',
            'title' => 'Submit evidence', 'due_at' => now()->addDays(7), 'created_by' => $staff->id,
        ]);

        $this->actingAs($claimant->user)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'waived', 'reason' => 'Agreed with the other side'])
            ->assertStatus(403);
    }

    public function test_staff_waiving_a_deadline_without_a_reason_is_rejected(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'deadline_type' => 'evidence_due',
            'title' => 'Submit evidence', 'due_at' => now()->addDays(7), 'created_by' => $staff->id,
        ]);

        $this->actingAs($staff)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'waived'])
            ->assertStatus(400);
    }

    public function test_staff_can_waive_a_deadline_with_a_reason(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'deadline_type' => 'evidence_due',
            'title' => 'Submit evidence', 'due_at' => now()->addDays(7), 'created_by' => $staff->id,
        ]);

        $this->actingAs($staff)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'waived', 'reason' => 'Parties agreed to settle this point'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'waived');

        // AAK Arbitration System Audit, A-15: deadline transitions reach audit_logs, not just the in-app case timeline.
        $this->assertDatabaseHas('audit_logs', ['action' => 'deadline_waived', 'entity_type' => 'deadline', 'entity_id' => $deadline->id]);
    }

    public function test_a_deadline_with_no_accountable_actor_cannot_be_completed_by_a_party(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'deadline_type' => 'award_due',
            'title' => 'Issue award', 'due_at' => now()->addDays(30), 'created_by' => $staff->id,
        ]);

        $this->actingAs($claimant->user)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'completed'])
            ->assertStatus(403);
    }

    public function test_a_deadline_with_no_accountable_actor_can_be_completed_by_staff(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeCaseWithTwoParties($staff);
        $deadline = Deadline::create([
            'case_id' => $case->id, 'deadline_type' => 'award_due',
            'title' => 'Issue award', 'due_at' => now()->addDays(30), 'created_by' => $staff->id,
        ]);

        $this->actingAs($staff)
            ->patchJson("/api/deadlines/{$deadline->id}", ['status' => 'completed'])
            ->assertStatus(200);
    }
}
