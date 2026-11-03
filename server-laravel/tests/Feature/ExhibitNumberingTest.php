<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\CaseParty;
use App\Models\Document;
use App\Models\Filing;
use App\Models\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Exhibit numbers (C-001, R-001, ...) - a claimant/respondent's exhibits
 * numbered continuously across every filing on their side of the case, the
 * same convention Opus 2 and institutional arbitration practice use. A
 * filing's own main document never gets a number, and neither does
 * anything filed with no claimant/respondent party.
 */
class ExhibitNumberingTest extends TestCase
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

    /** @return array{0: ArbitrationCase, 1: Party, 2: Party} */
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

    private function makeDocument(ArbitrationCase $case, User $uploader): Document
    {
        $document = Document::create([
            'case_id' => $case->id, 'uploaded_by' => $uploader->id, 'document_type' => 'evidence',
            'visibility' => 'shared_all_parties', 'file_name' => 'exhibit-'.uniqid().'.pdf', 'storage_path' => 'x.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 100, 'checksum_sha256' => str_repeat('a', 64),
            'scan_status' => 'clean',
        ]);
        $document->refresh();

        return $document;
    }

    public function test_a_filings_main_document_gets_no_number_but_its_exhibits_do(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $main = $this->makeDocument($case, $claimant->user);
        $exhibitOne = $this->makeDocument($case, $claimant->user);
        $exhibitTwo = $this->makeDocument($case, $claimant->user);

        $response = $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_claim',
            'title' => 'Claimant statement',
            'documentPublicIds' => [$main->public_id, $exhibitOne->public_id, $exhibitTwo->public_id],
        ])->assertStatus(201);

        $docs = collect($response->json('documents'))->keyBy('public_id');
        $this->assertNull($docs[$main->public_id]['pivot']['exhibit_number']);
        $this->assertSame('C-001', $docs[$exhibitOne->public_id]['pivot']['exhibit_number']);
        $this->assertSame('C-002', $docs[$exhibitTwo->public_id]['pivot']['exhibit_number']);
    }

    public function test_numbering_continues_across_separate_filings_on_the_same_side(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);

        $firstFiling = $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_claim',
            'title' => 'First filing',
            'documentPublicIds' => [
                $this->makeDocument($case, $claimant->user)->public_id,
                $this->makeDocument($case, $claimant->user)->public_id,
            ],
        ])->assertStatus(201);
        $this->assertSame('C-001', collect($firstFiling->json('documents'))[1]['pivot']['exhibit_number']);

        $secondFiling = $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'reply',
            'title' => 'Second filing',
            'documentPublicIds' => [
                $this->makeDocument($case, $claimant->user)->public_id,
                $this->makeDocument($case, $claimant->user)->public_id,
            ],
        ])->assertStatus(201);
        $this->assertSame('C-002', collect($secondFiling->json('documents'))[1]['pivot']['exhibit_number']);
    }

    public function test_claimant_and_respondent_exhibits_are_numbered_independently(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant, $respondent] = $this->makeCaseWithTwoParties($staff);

        // Real logins throughout, not actingAs() - switching actingAs()
        // between two different users within one test doesn't reliably
        // swap who the next request is authenticated as, even with
        // Auth::forgetGuards() in between (see MfaTest/DebugAuthSwitch
        // notes elsewhere in this suite); a real login always does.
        $this->postJson('/api/auth/login', ['email' => $claimant->user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $claimantFiling = $this->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_claim',
            'title' => 'Claimant statement',
            'documentPublicIds' => [
                $this->makeDocument($case, $claimant->user)->public_id,
                $this->makeDocument($case, $claimant->user)->public_id,
            ],
        ])->assertStatus(201);
        $this->assertSame('C-001', collect($claimantFiling->json('documents'))[1]['pivot']['exhibit_number']);

        $this->postJson('/api/auth/logout')->assertStatus(200);
        Auth::forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $respondent->user->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $respondentFiling = $this->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_defence',
            'title' => 'Respondent statement',
            'documentPublicIds' => [
                $this->makeDocument($case, $respondent->user)->public_id,
                $this->makeDocument($case, $respondent->user)->public_id,
            ],
        ])->assertStatus(201);
        $this->assertSame('R-001', collect($respondentFiling->json('documents'))[1]['pivot']['exhibit_number']);
    }

    public function test_a_late_exhibit_attached_after_the_fact_gets_the_next_number(): void
    {
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $filing = $this->actingAs($claimant->user)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'statement_of_claim',
            'title' => 'Claimant statement',
            'documentPublicIds' => [
                $this->makeDocument($case, $claimant->user)->public_id,
                $this->makeDocument($case, $claimant->user)->public_id,
            ],
        ])->assertStatus(201);
        $filingId = $filing->json('id');
        $lateExhibit = $this->makeDocument($case, $claimant->user);

        $response = $this->actingAs($claimant->user)
            ->postJson("/api/filings/{$filingId}/documents", [
                'documentPublicId' => $lateExhibit->public_id,
                'documentRole' => 'exhibit',
            ])->assertStatus(200);

        $docs = collect($response->json('documents'))->keyBy('public_id');
        $this->assertSame('C-002', $docs[$lateExhibit->public_id]['pivot']['exhibit_number']);
    }

    public function test_a_filing_with_no_party_gets_no_exhibit_numbers(): void
    {
        $staff = $this->makeUser('staff');
        [$case] = $this->makeCaseWithTwoParties($staff);
        $main = $this->makeDocument($case, $staff);
        $exhibit = $this->makeDocument($case, $staff);

        $response = $this->actingAs($staff)->postJson("/api/cases/{$case->id}/filings", [
            'filingType' => 'procedural_order',
            'title' => 'Tribunal procedural order',
            'documentPublicIds' => [$main->public_id, $exhibit->public_id],
        ])->assertStatus(201);

        $docs = collect($response->json('documents'))->keyBy('public_id');
        $this->assertNull($docs[$main->public_id]['pivot']['exhibit_number']);
        $this->assertNull($docs[$exhibit->public_id]['pivot']['exhibit_number']);
    }

    public function test_filing_data_this_test_file_relies_on_still_round_trips_through_the_filing_model(): void
    {
        // Guards the assumption every test above depends on: withPivot()
        // actually exposes exhibit_number in the JSON the API returns.
        $staff = $this->makeUser('staff');
        [$case, $claimant] = $this->makeCaseWithTwoParties($staff);
        $filing = Filing::create([
            'case_id' => $case->id, 'party_id' => $claimant->id, 'submitted_by_user_id' => $claimant->user->id,
            'filing_type' => 'statement_of_claim', 'title' => 'Claimant statement',
        ]);
        $document = $this->makeDocument($case, $claimant->user);
        $filing->documents()->attach($document->id, ['sort_order' => 0, 'document_role' => 'exhibit', 'exhibit_number' => 'C-007']);

        $loaded = Filing::with('documents')->findOrFail($filing->id);

        $this->assertSame('C-007', $loaded->documents->first()->pivot->exhibit_number);
    }
}
