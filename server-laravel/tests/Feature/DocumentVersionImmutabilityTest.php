<?php

namespace Tests\Feature;

use App\Contracts\DocumentScanner;
use App\Models\ArbitrationCase;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\Support\FakeDocumentScanner;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-03: every version's bytes are kept
 * forever and independently downloadable, write access is narrower than
 * read access, and change reasons actually get recorded.
 */
class DocumentVersionImmutabilityTest extends TestCase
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

    private function makeCase(User $staff): ArbitrationCase
    {
        return ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(),
            'dispute_value' => 1000000, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);
    }

    private function bindScanner(string $result = 'clean'): void
    {
        $scanner = new FakeDocumentScanner();
        $scanner->result = $result;
        $this->app->instance(DocumentScanner::class, $scanner);
    }

    public function test_uploading_a_new_version_preserves_the_old_files_bytes_on_disk(): void
    {
        $this->bindScanner();
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id, 'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', 'version one content'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');

        $v1Document = Document::where('public_id', $publicId)->firstOrFail();
        $v1StoragePath = $v1Document->storage_path;
        $v1AbsolutePath = config('app.document_storage_path').DIRECTORY_SEPARATOR.$v1StoragePath;
        $this->assertFileExists($v1AbsolutePath);

        $this->actingAs($staff)->postJson("/api/documents/{$publicId}/versions", [
            'file' => UploadedFile::fake()->createWithContent('v2.pdf', 'version two content, different'),
        ])->assertStatus(200);

        // The old file is still there - not deleted when superseded.
        $this->assertFileExists($v1AbsolutePath);
        $this->assertSame('version one content', file_get_contents($v1AbsolutePath));
    }

    public function test_both_versions_are_independently_downloadable_with_correct_content(): void
    {
        $this->bindScanner();
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id, 'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', 'version one content'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');

        $this->actingAs($staff)->postJson("/api/documents/{$publicId}/versions", [
            'file' => UploadedFile::fake()->createWithContent('v2.pdf', 'version two content, different'),
        ])->assertStatus(200);

        // Current (v2) via the normal download route.
        $current = $this->actingAs($staff)->getJson("/api/documents/{$publicId}")->assertStatus(200);
        $this->assertSame('version two content, different', $current->streamedContent());

        // Archived v1 via the version-specific route.
        $v1 = $this->actingAs($staff)->getJson("/api/documents/{$publicId}/versions/1")->assertStatus(200);
        $this->assertSame('version one content', $v1->streamedContent());
    }

    public function test_the_change_reason_is_actually_recorded(): void
    {
        $this->bindScanner();
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id, 'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', 'version one'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');

        $this->actingAs($staff)->postJson("/api/documents/{$publicId}/versions", [
            'file' => UploadedFile::fake()->createWithContent('v2.pdf', 'version two'),
            'changeReason' => 'Corrected a transcription error on page 3',
        ])->assertStatus(200);

        $this->assertSame(
            'Corrected a transcription error on page 3',
            DocumentVersion::where('version_number', 1)->value('change_reason'),
        );
    }

    public function test_a_party_who_can_view_but_did_not_upload_the_document_cannot_replace_it(): void
    {
        $this->bindScanner();
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);
        $otherPartyUser = $this->makeUser('party');

        // Real logins throughout, not actingAs() - switching actingAs()
        // (or mixing it with a later real login for a different user)
        // doesn't reliably carry through for a subsequent request in this
        // harness, even with Auth::forgetGuards() in between.
        $this->postJson('/api/auth/login', ['email' => $staff->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $upload = $this->postJson('/api/documents', [
            'caseId' => $case->id, 'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', 'version one'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');

        // Widen visibility so the party can at least view it (uploaded by
        // staff, not them) - admin/registrar only, not plain staff (RBAC
        // audit follow-up), hence the separate actor here.
        $registrar = $this->makeUser('registrar');
        $this->postJson('/api/auth/logout')->assertStatus(200);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $registrar->email, 'password' => 'CorrectHorse1!'])->assertStatus(200);
        $this->patchJson("/api/documents/{$publicId}/visibility", ['visibility' => 'shared_all_parties'])
            ->assertStatus(200);

        $this->postJson('/api/auth/logout')->assertStatus(200);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $otherPartyUser->email, 'password' => 'CorrectHorse1!'])
            ->assertStatus(200);
        $this->postJson("/api/documents/{$publicId}/versions", ['file' => UploadedFile::fake()->createWithContent('v2.pdf', 'tampered')])
            ->assertStatus(403);
    }

    public function test_an_archived_version_stuck_at_pending_scan_cannot_be_downloaded(): void
    {
        $this->bindScanner('clean');
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id, 'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', 'version one'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');

        $this->actingAs($staff)->postJson("/api/documents/{$publicId}/versions", [
            'file' => UploadedFile::fake()->createWithContent('v2.pdf', 'version two'),
        ])->assertStatus(200);

        // Simulate v1 (now archived) having never actually finished scanning
        // before it was superseded - storeVersion() copied whatever its
        // scan_status was at that moment, which here was 'clean'.
        DocumentVersion::where('version_number', 1)->update(['scan_status' => 'pending']);

        $this->actingAs($staff)->getJson("/api/documents/{$publicId}/versions/1")->assertStatus(423);
    }

    public function test_listing_versions_includes_the_current_version_and_history(): void
    {
        $this->bindScanner();
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id, 'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', 'version one'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');
        $this->actingAs($staff)->postJson("/api/documents/{$publicId}/versions", [
            'file' => UploadedFile::fake()->createWithContent('v2.pdf', 'version two'),
        ])->assertStatus(200);

        $response = $this->actingAs($staff)->getJson("/api/documents/{$publicId}/versions")->assertStatus(200);
        $versions = collect($response->json());

        $this->assertCount(2, $versions);
        $this->assertTrue($versions->firstWhere('version', 2)['current']);
        $this->assertFalse($versions->firstWhere('version', 1)['current']);
    }
}
