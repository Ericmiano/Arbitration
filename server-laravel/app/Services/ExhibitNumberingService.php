<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Case-wide (not per-filing) sequential exhibit numbering - "C-001",
 * "R-003" - the same convention Opus 2 and most institutional arbitration
 * practice use: each side's exhibits are numbered continuously across every
 * filing in the case, not restarted per filing.
 */
class ExhibitNumberingService
{
    /**
     * Returns null (no number assigned) unless this is actually an exhibit
     * attached on behalf of a claimant or respondent - a filing's main
     * document never gets one, and neither does one filed by an 'other'
     * party or with no party at all (a staff procedural filing).
     */
    public static function assign(int $caseId, ?string $partyRole, string $documentRole): ?string
    {
        if ($documentRole !== 'exhibit') {
            return null;
        }

        $prefix = match ($partyRole) {
            'claimant' => 'C',
            'respondent' => 'R',
            default => null,
        };
        if ($prefix === null) {
            return null;
        }

        return DB::transaction(function () use ($caseId, $prefix) {
            // Idempotent "create the counter row if it doesn't exist yet" -
            // safe even if two transactions race to create the first-ever
            // row for this (case, prefix) pair.
            DB::statement(
                'INSERT INTO exhibit_number_sequences (case_id, prefix, next_number) VALUES (?, ?, 1) '
                .'ON DUPLICATE KEY UPDATE case_id = case_id',
                [$caseId, $prefix]
            );

            // Locks this row for the rest of the transaction - a second
            // concurrent exhibit attachment on the same side of the same
            // case blocks here until this one commits, so two exhibits can
            // never be handed the same number.
            $number = DB::table('exhibit_number_sequences')
                ->where('case_id', $caseId)
                ->where('prefix', $prefix)
                ->lockForUpdate()
                ->value('next_number');

            DB::table('exhibit_number_sequences')
                ->where('case_id', $caseId)
                ->where('prefix', $prefix)
                ->increment('next_number');

            return sprintf('%s-%03d', $prefix, $number);
        });
    }
}
