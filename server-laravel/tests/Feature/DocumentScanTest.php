<?php

namespace Tests\Feature;

use App\Contracts\DocumentScanner;
use App\Models\ArbitrationCase;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\Support\FakeDocumentScanner;
use Tests\TestCase;

/**
 * AAK Arbitration System Audit, A-04: nothing is downloadable while
 * scan_status isn't 'clean', and the scanner is the only thing that moves
 * it out of 'pending' - never a silent fallback to clean.
 */
class DocumentScanTest extends TestCase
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

    private function bindScanner(string $result): FakeDocumentScanner
    {
        $scanner = new FakeDocumentScanner();
        $scanner->result = $result;
        $this->app->instance(DocumentScanner::class, $scanner);

        return $scanner;
    }

    public function test_a_clean_scan_makes_the_document_downloadable(): void
    {
        $this->bindScanner('clean');
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id,
            'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('evidence.pdf', '%PDF-1.4 fake content for tests'),
        ])->assertStatus(201);

        $document = Document::where('public_id', $upload->json('publicId'))->firstOrFail();
        $this->assertSame('clean', $document->scan_status);

        $this->getJson("/api/documents/{$document->public_id}")->assertStatus(200);
    }

    public function test_an_infected_scan_blocks_download_and_is_audited(): void
    {
        $this->bindScanner('infected');
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id,
            'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('evidence.pdf', '%PDF-1.4 fake content for tests'),
        ])->assertStatus(201);

        $document = Document::where('public_id', $upload->json('publicId'))->firstOrFail();
        $this->assertSame('infected', $document->scan_status);

        $this->getJson("/api/documents/{$document->public_id}")->assertStatus(423);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document_infected',
            'entity_type' => 'document',
            'entity_id' => $document->id,
        ]);
    }

    public function test_a_scanner_failure_fails_closed_not_clean(): void
    {
        $this->bindScanner('error');
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id,
            'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('evidence.pdf', '%PDF-1.4 fake content for tests'),
        ])->assertStatus(201);

        $document = Document::where('public_id', $upload->json('publicId'))->firstOrFail();
        $this->assertSame('error', $document->scan_status);

        $this->getJson("/api/documents/{$document->public_id}")->assertStatus(423);
    }

    public function test_a_pending_scan_blocks_download(): void
    {
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);
        $document = Document::create([
            'case_id' => $case->id, 'uploaded_by' => $staff->id, 'document_type' => 'evidence',
            'visibility' => 'staff_arbitrator', 'file_name' => 'still-scanning.pdf',
            'storage_path' => 'does-not-matter.pdf', 'mime_type' => 'application/pdf',
            'file_size' => 100, 'checksum_sha256' => str_repeat('a', 64), 'scan_status' => 'pending',
        ]);
        $document->refresh(); // public_id is a DB-generated default, not set until re-read

        $this->actingAs($staff)
            ->getJson("/api/documents/{$document->public_id}")
            ->assertStatus(423);
    }

    public function test_a_new_version_is_re_scanned_before_it_is_downloadable(): void
    {
        $scanner = $this->bindScanner('clean');
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $upload = $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id,
            'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('v1.pdf', '%PDF-1.4 fake content for tests'),
        ])->assertStatus(201);
        $publicId = $upload->json('publicId');

        $scanner->result = 'infected';
        $this->actingAs($staff)->postJson("/api/documents/{$publicId}/versions", [
            'file' => UploadedFile::fake()->createWithContent('v2.pdf', '%PDF-1.4 fake content for tests'),
        ])->assertStatus(200);

        $document = Document::where('public_id', $publicId)->firstOrFail();
        $this->assertSame('infected', $document->scan_status);
        $this->getJson("/api/documents/{$publicId}")->assertStatus(423);
    }
}
