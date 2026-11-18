<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\Assignment;
use App\Models\CaseTribunal;
use App\Models\Document;
use App\Models\TribunalMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-07: an arbitrator keeps case/document
 * access only while actively serving (ongoing) or after properly finishing
 * (completed) - not after withdrawing, being recused, removed or replaced.
 */
class ArbitratorAccessRevocationTest extends TestCase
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

    private function makeCase(User $staff): ArbitrationCase
    {
        return ArbitrationCase::create([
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
    }

    private function makeAssignment(ArbitrationCase $case, Arbitrator $arbitrator, string $status): Assignment
    {
        return Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $case->created_by,
            'status' => $status, 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);
    }

    public function test_an_ongoing_assignment_grants_case_access(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'ongoing');

        $this->actingAs($arbitrator->user)->getJson("/api/cases/{$case->id}")->assertStatus(200);
    }

    public function test_a_completed_assignment_still_grants_case_access(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'completed');

        $this->actingAs($arbitrator->user)->getJson("/api/cases/{$case->id}")->assertStatus(200);
    }

    public function test_a_withdrawn_assignment_no_longer_grants_case_access(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'withdrawn');

        $this->actingAs($arbitrator->user)->getJson("/api/cases/{$case->id}")->assertStatus(404);
    }

    public function test_a_reassigned_assignment_no_longer_grants_case_access(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'reassigned');

        $this->actingAs($arbitrator->user)->getJson("/api/cases/{$case->id}")->assertStatus(404);
    }

    public function test_a_withdrawn_arbitrator_can_no_longer_download_case_documents(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'withdrawn');

        $document = Document::create([
            'case_id' => $case->id, 'uploaded_by' => $staff->id, 'document_type' => 'evidence',
            'visibility' => 'staff_arbitrator', 'file_name' => 'evidence.pdf',
            'storage_path' => 'does-not-matter.pdf', 'mime_type' => 'application/pdf',
            'file_size' => 100, 'checksum_sha256' => str_repeat('a', 64), 'scan_status' => 'clean',
        ]);
        $document->refresh();

        $this->actingAs($arbitrator->user)
            ->getJson("/api/documents/{$document->public_id}")
            ->assertStatus(403);
    }

    public function test_a_recused_tribunal_member_can_no_longer_view_the_tribunal(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'constituted']);
        TribunalMember::create([
            'tribunal_id' => $tribunal->id, 'arbitrator_id' => $arbitrator->id, 'role' => 'sole_arbitrator',
            'appointed_by' => $staff->id, 'status' => 'recused',
        ]);
        $this->makeAssignment($case, $arbitrator, 'reassigned');

        $this->actingAs($arbitrator->user)->getJson("/api/cases/{$case->id}/tribunal")->assertStatus(403);
    }

    public function test_an_accepted_tribunal_member_can_view_the_tribunal(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $tribunal = CaseTribunal::create(['case_id' => $case->id, 'tribunal_type' => 'sole', 'status' => 'constituted']);
        TribunalMember::create([
            'tribunal_id' => $tribunal->id, 'arbitrator_id' => $arbitrator->id, 'role' => 'sole_arbitrator',
            'appointed_by' => $staff->id, 'status' => 'accepted',
        ]);

        $this->actingAs($arbitrator->user)->getJson("/api/cases/{$case->id}/tribunal")->assertStatus(200);
    }

    public function test_a_withdrawn_arbitrator_no_longer_sees_the_case_in_their_case_list(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'withdrawn');

        $response = $this->actingAs($arbitrator->user)->getJson('/api/cases')->assertStatus(200);

        $this->assertFalse(collect($response->json('data'))->contains('id', $case->id));
    }

    public function test_an_ongoing_assignment_still_shows_the_case_in_their_case_list(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitrator = $this->makeArbitrator();
        $this->makeAssignment($case, $arbitrator, 'ongoing');

        $response = $this->actingAs($arbitrator->user)->getJson('/api/cases')->assertStatus(200);

        $this->assertTrue(collect($response->json('data'))->contains('id', $case->id));
    }
}
