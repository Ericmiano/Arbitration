<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * award_challenged alone couldn't distinguish "a challenge was filed" from
 * "the challenge succeeded" - a filed-but-ultimately-dismissed challenge is
 * not a finding against the arbitrator, and treating it as one penalizes
 * them for something a later ruling cleared them of. Null/'pending' scores
 * as unchallenged until resolved; only 'upheld' reduces the outcome
 * component (AAK Arbitration System Audit, A-18).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->enum('award_challenge_resolution', ['pending', 'upheld', 'dismissed'])
                ->nullable()->after('award_challenged');
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropColumn('award_challenge_resolution');
        });
    }
};
