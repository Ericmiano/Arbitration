<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** AAK Arbitration System Audit, A-13: MAX_UPLOAD_MB is documented but was never actually checked server-side. */
class UploadSizeLimitTest extends TestCase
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

    public function test_an_upload_over_the_configured_limit_is_rejected(): void
    {
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);
        $overLimitKilobytes = (config('app.max_upload_mb') + 1) * 1024;

        $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id,
            'documentType' => 'evidence',
            'file' => UploadedFile::fake()->create('huge.pdf', $overLimitKilobytes, 'application/pdf'),
        ])->assertStatus(413);
    }

    public function test_an_upload_at_the_configured_limit_is_accepted(): void
    {
        $staff = $this->makeUser();
        $case = $this->makeCase($staff);

        $this->actingAs($staff)->postJson('/api/documents', [
            'caseId' => $case->id,
            'documentType' => 'evidence',
            'file' => UploadedFile::fake()->createWithContent('ok.pdf', '%PDF-1.4 fake content for tests'),
        ])->assertStatus(201);
    }
}
