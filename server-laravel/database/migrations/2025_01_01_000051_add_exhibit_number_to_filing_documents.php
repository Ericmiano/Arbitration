<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('filing_documents', function (Blueprint $table) {
            // e.g. "C-001", "R-003" - assigned once, by ExhibitNumberingService,
            // the moment a document is attached with document_role 'exhibit'.
            // Null for the filing's main document and for anything attached
            // to a filing with no claimant/respondent party.
            $table->string('exhibit_number', 10)->nullable()->after('document_role');
        });
    }

    public function down(): void
    {
        Schema::table('filing_documents', function (Blueprint $table) {
            $table->dropColumn('exhibit_number');
        });
    }
};
