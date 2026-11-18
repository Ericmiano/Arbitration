<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\Assignment;
use App\Models\CaseParty;
use App\Models\Document;
use App\Models\Filing;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-08: a filing's party attribution comes
 * from the session, never the request, and a document you can't view
 * can't be smuggled into visibility via a filing.
 */
class FilingAttributionTest extends TestCase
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
            'dispute_value' => 1000000, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $claimant->id, 'role' => 'claimant']);
        CaseParty::create(['case_id' => $case->id, 'party_id' => $respondent->id, 'role' => 'respondent']);

        return [$case, $claimant, $respondent];
    }

    private function makeDocument(ArbitrationCase $case, User $uploader, string $visibility = 'staff_arbitrator'): Document
    {
        $document = Document::create([
            'case_id' => $case->id, 'uploaded_by' => $uploader->id, 'document_type' => 'evidence',
            'visibility' => $visibility, 'file_name' => 'evidence.pdf', 'storage_path' => 'x.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 100, 'checksum_sha256' => str_repeat('a', 64),
            'scan_status' => 'clean',
        ]);
        $document->refresh();

        return $document;
    }

    public function test_a_party_filing_is_attributed_to_themselves_regardless_of_the_request_body(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant, $respondent] = $this->makeCaseWithTwoParties($staff);

        $response = $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'partyId' => $respondent->id,
            'filingType' => 'statement_of_claim',
            'title' => 'Claimant statement',
        ])->assertStatus(201);

        $filing = Filing::findOrFail($response->json('id'));
        $this->assertSame($claimant->id, $filing->party_id);
    }

    public function test_an_arbitrator_cannot_submit_a_filing_even_when_assigned_to_the_case(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeCaseWithTwoParties($staff);
        $arbitratorUser = $this->makeUser('arbitrator');
        $arbitrator = Arbitrator::create([
            'user_id' => $arbitratorUser->id, 'full_name' => 'Arbitrator', 'status' => 'active', 'joined_at' => now()->subYear(),
        ]);
        Assignment::create([
            'case_id' => $case->id, 'arbitrator_id' => $arbitrator->id, 'assigned_by' => $staff->id,
            'status' => 'ongoing', 'assigned_at' => now(), 'due_date' => now()->addMonth(),
        ]);

        $this->actingAs($arbitratorUser)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'procedural_order',
            'title' => 'Order',
        ])->assertStatus(403);
    }

    public function test_staff_cannot_attribute_a_filing_to_a_party_not_on_the_case(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeCaseWithTwoParties($staff);
        $outsider = Party::create(['type' => 'individual', 'full_name' => 'Unrelated Co']);

        $this->actingAs($staff)->postJson("/api/cases/{$case->id}/filings", [
            'partyId' => $outsider->id,
            'filingType' => 'statement_of_claim',
            'title' => 'Mislabeled filing',
        ])->assertStatus(400);
    }

    public function test_a_party_cannot_attach_a_document_they_cannot_view_to_their_own_filing(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant, $respondent] = $this->makeCaseWithTwoParties($staff);
        // Uploaded by the respondent, uploader_only - claimant has no view right.
        $secretDocument = $this->makeDocument($case, $respondent->user, 'uploader_only');

        $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_claim',
            'title' => 'Claimant statement',
            'documentPublicIds' => [$secretDocument->public_id],
        ])->assertStatus(403);
    }

    public function test_a_party_can_attach_a_document_shared_with_all_parties(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $sharedDocument = $this->makeDocument($case, $staff, 'shared_all_parties');

        $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_claim',
            'title' => 'Claimant statement',
            'documentPublicIds' => [$sharedDocument->public_id],
        ])->assertStatus(201);
    }

    public function test_attaching_a_document_the_caller_cannot_view_to_an_existing_filing_is_rejected(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant, $respondent] = $this->makeCaseWithTwoParties($staff);
        $filing = Filing::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'submitted_by_user_id' => $claimant->user->id,
            'filing_type' => 'statement_of_claim', 'title' => 'Claimant statement',
        ]);
        $secretDocument = $this->makeDocument($case, $respondent->user, 'uploader_only');

        $this->actingAs($claimant->user)
            ->postJson("/api/filings/{$filing->id}/documents", ['documentPublicId' => $secretDocument->public_id])
            ->assertStatus(403);
    }

    public function test_the_filing_list_hides_documents_the_viewer_cannot_see(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant, $respondent] = $this->makeCaseWithTwoParties($staff);
        $sharedDocument = $this->makeDocument($case, $staff, 'shared_all_parties');
        $secretDocument = $this->makeDocument($case, $respondent->user, 'uploader_only');

        $filing = Filing::create([
            'case_id' => $case->id, 'party_id' => $respondent->id, 'submitted_by_user_id' => $respondent->user->id,
            'filing_type' => 'statement_of_defence', 'title' => 'Respondent statement',
        ]);
        $filing->documents()->attach([$sharedDocument->id => ['sort_order' => 0], $secretDocument->id => ['sort_order' => 1]]);

        $response = $this->actingAs($claimant->user)->getJson("/api/cases/{$case->id}/filings")->assertStatus(200);

        $documentIds = collect($response->json('0.documents'))->pluck('public_id');
        $this->assertTrue($documentIds->contains($sharedDocument->public_id));
        $this->assertFalse($documentIds->contains($secretDocument->public_id));
    }
}
