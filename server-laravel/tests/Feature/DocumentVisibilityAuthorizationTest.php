<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** RBAC audit follow-up: changing a document's visibility is admin/registrar only now, not general staff - a mistake here can expose a confidential document to a party who shouldn't see it. */
class DocumentVisibilityAuthorizationTest extends TestCase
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

    private function makeDocument(User $staff): Document
    {
        $case = ArbitrationCase::create([
            'case_number' => 'AAK/TEST/'.uniqid(), 'dispute_value' => 1000000, 'currency' => 'KES',
            'category' => 'construction', 'description' => 'd', 'basis' => 'contractual_clause',
            'sla_tier' => 'standard', 'status' => 'ongoing', 'created_by' => $staff->id,
        ]);

        $document = Document::create([
            'case_id' => $case->id, 'uploaded_by' => $staff->id, 'document_type' => 'evidence',
            'visibility' => 'uploader_only', 'file_name' => 'x.pdf', 'storage_path' => 'x.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 100, 'checksum_sha256' => str_repeat('a', 64),
            'scan_status' => 'clean',
        ]);
        // public_id is populated after insert (DB-generated), not at
        // create() time - without this, it's still null here and the URL
        // built from it 404s/405s instead of matching the route.
        $document->refresh();

        return $document;
    }

    public function test_plain_staff_cannot_change_document_visibility(): void
    {
        $staff = $this->makeUser('staff');
        $document = $this->makeDocument($staff);

        $this->actingAs($staff)
            ->patchJson("/api/documents/{$document->public_id}/visibility", ['visibility' => 'shared_all_parties'])
            ->assertStatus(403);
    }

    public function test_registrar_can_change_document_visibility(): void
    {
        $staff = $this->makeUser('staff');
        $registrar = $this->makeUser('registrar');
        $document = $this->makeDocument($staff);

        $this->actingAs($registrar)
            ->patchJson("/api/documents/{$document->public_id}/visibility", ['visibility' => 'shared_all_parties'])
            ->assertStatus(200);
    }

    public function test_admin_can_change_document_visibility(): void
    {
        $staff = $this->makeUser('staff');
        $admin = $this->makeUser('admin');
        $document = $this->makeDocument($staff);

        $this->actingAs($admin)
            ->patchJson("/api/documents/{$document->public_id}/visibility", ['visibility' => 'shared_all_parties'])
            ->assertStatus(200);
    }
}
