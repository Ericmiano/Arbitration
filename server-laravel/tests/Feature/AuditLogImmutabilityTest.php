<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** AAK Arbitration System Audit, A-15: audit_logs is append-only at the database level, not just by code convention. */
class AuditLogImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private function makeLogRow(): AuditLog
    {
        return AuditLog::create([
            'user_id' => null,
            'action' => 'test_event',
            'entity_type' => 'test',
            'entity_id' => 1,
        ]);
    }

    public function test_an_audit_log_row_cannot_be_updated(): void
    {
        $log = $this->makeLogRow();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $log->update(['action' => 'tampered']);
    }

    public function test_an_audit_log_row_cannot_be_deleted(): void
    {
        $log = $this->makeLogRow();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/append-only/');

        $log->delete();
    }

    public function test_inserting_an_audit_log_row_still_works(): void
    {
        $log = $this->makeLogRow();

        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'action' => 'test_event']);
    }
}
