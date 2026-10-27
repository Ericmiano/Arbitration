<?php

namespace Tests\Feature;

use App\Models\Arbitrator;
use App\Models\ArbitrationCase;
use App\Models\Assignment;
use App\Models\CaseParty;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-17: the document register filters
 * visibility in SQL (DocumentAccessService::scopeVisible()) rather than
 * loading a batch and discarding rows in PHP - same rules as canView(),
 * verified here from the other direction (the listing, not a single
 * document's access check).
 */
class DocumentRegisterVisibilityTest extends TestCase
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

    private function makeCase(User $staff): ArbitrationCase
    {
        return ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(),
            'dispute_value' => 1000000, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);
    }

    private function makeDocument(ArbitrationCase $case, User $uploader, string $visibility, string $name): Document
    {
        $document = Document::create([
            'case_id' => $case->id, 'uploaded_by' => $uploader->id, 'document_type' => 'evidence',
            'visibility' => $visibility, 'file_name' => $name, 'storage_path' => $name,
            'mime_type' => 'application/pdf', 'file_size' => 100, 'checksum_sha256' => str_repeat('a', 64),
            'scan_status' => 'clean',
        ]);
        $document->refresh();

        return $document;
    }

    public function test_staff_see_every_document_regardless_of_visibility(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $this->makeDocument($case, $staff, 'uploader_only', 'secret.pdf');
        $this->makeDocument($case, $staff, 'shared_all_parties', 'open.pdf');

        $response = $this->actingAs($staff)->getJson('/api/documents')->assertStatus(200);
        $this->assertCount(2, $response->json());
    }

    public function test_a_party_sees_their_own_upload_and_shared_documents_but_not_the_other_sides_private_one(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $claimantUser = $this->makeUser('party');
        $respondentUser = $this->makeUser('party');
        $claimant = Party::create(['user_id' => $claimantUser->id, 'type' => 'individual', 'full_name' => 'Claimant']);
        $respondent = Party::create(['user_id' => $respondentUser->id, 'type' => 'individual', 'full_name' => 'Respondent']);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $claimant->id, 'role' => 'claimant']);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $respondent->id, 'role' => 'respondent']);

        $ownUpload = $this->makeDocument($case, $claimantUser, 'uploader_only', 'mine.pdf');
        $sharedDoc = $this->makeDocument($case, $staff, 'shared_all_parties', 'shared.pdf');
        $explicitShare = $this->makeDocument($case, $staff, 'staff_arbitrator', 'specifically-shared.pdf');
        DocumentShare::create(['document_id' => $explicitShare->id, 'party_id' => $claimant->id, 'granted_by' => $staff->id]);
        $respondentsSecret = $this->makeDocument($case, $respondentUser, 'uploader_only', 'respondent-secret.pdf');

        $response = $this->actingAs($claimantUser)->getJson('/api/documents')->assertStatus(200);
        $fileNames = collect($response->json())->pluck('fileName');

        $this->assertTrue($fileNames->contains('mine.pdf'));
        $this->assertTrue($fileNames->contains('shared.pdf'));
        $this->assertTrue($fileNames->contains('specifically-shared.pdf'));
        $this->assertFalse($fileNames->contains('respondent-secret.pdf'));
    }

    public function test_a_withdrawn_arbitrator_sees_no_documents_for_that_case_in_the_register(): void
    {
        $staff = $this->makeUser('staff');
        $case = $this->makeCase($staff);
        $arbitratorUser = $this->makeUser('arbitrator');
        $arbitrator = Arbitrator::create([
            'user_id' => $arbitratorUser->id, 'full_name' => 'Arbitrator', 'status' => 'active', 'joined_at' => now()->subYear(),
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'withdrawn', 'assigned_at' => now()->subMonth(), 'due_date' => now()->addMonth(),
        ]);
        $this->makeDocument($case, $staff, 'staff_arbitrator', 'evidence.pdf');

        $response = $this->actingAs($arbitratorUser)->getJson('/api/documents')->assertStatus(200);
        $this->assertCount(0, $response->json());
    }

    public function test_the_register_query_count_does_not_grow_with_the_number_of_documents(): void
    {
        $staff = $this->makeUser('staff');
        $claimantUser = $this->makeUser('party');
        $claimant = Party::create(['user_id' => $claimantUser->id, 'type' => 'individual', 'full_name' => 'Claimant']);

        for ($i = 0; $i < 8; $i++) {
            $case = $this->makeCase($staff);
            CaseParty::create(['case_id' => $case->id, 'party_id' => $claimant->id, 'role' => 'claimant']);
            $this->makeDocument($case, $staff, 'shared_all_parties', "doc-{$i}.pdf");
        }

        DB::enableQueryLog();
        $this->actingAs($claimantUser)->getJson('/api/documents')->assertStatus(200);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // A fixed handful of queries (resolve the party, the main select,
        // whatever auth/session middleware needs) - not one per document,
        // which the old filter(canView) approach was.
        $this->assertLessThan(8, $queryCount);
    }
}
