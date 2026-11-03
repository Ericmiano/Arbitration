<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backs ExhibitNumberingService the same way case_number_sequences backs
 * CaseNumberService - a dedicated counter row per (case, side), incremented
 * under a row lock, rather than MAX(exhibit_number)+1 racing under
 * concurrent exhibit attachment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exhibit_number_sequences', function (Blueprint $table) {
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            // 'C' (claimant) or 'R' (respondent) - a filing with no party or
            // an 'other' party role never gets exhibit numbers, so no third
            // prefix exists here.
            $table->char('prefix', 1);
            $table->unsignedInteger('next_number')->default(1);

            $table->primary(['case_id', 'prefix']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exhibit_number_sequences');
    }
};
