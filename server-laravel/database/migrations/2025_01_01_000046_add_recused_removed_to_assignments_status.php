<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets an assignment record *why* it stopped, not just that it did -
 * ScoringService needs this to stop treating a recusal (stepping back over
 * a conflict - the responsible action) the same as an ordinary withdrawal
 * for workload purposes (AAK Arbitration System Audit, A-18).
 * TribunalController::withdrawMember() already collects this exact
 * distinction (its own 'status' param is withdrawn|recused|removed) but
 * previously collapsed it to the single 'withdrawn' value here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE assignments MODIFY status ENUM('ongoing', 'completed', 'withdrawn', 'reassigned', 'recused', 'removed') NOT NULL DEFAULT 'ongoing'");
    }

    public function down(): void
    {
        DB::statement("UPDATE assignments SET status = 'withdrawn' WHERE status IN ('recused', 'removed')");
        DB::statement("ALTER TABLE assignments MODIFY status ENUM('ongoing', 'completed', 'withdrawn', 'reassigned') NOT NULL DEFAULT 'ongoing'");
    }
};
