<?php

namespace App\Services;

use App\Models\Arbitrator;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\Party;
use App\Models\User;

/**
 * Shared with FilingController: a filing's document list is exactly the
 * kind of place document visibility must still be enforced - grouping a
 * document into a filing, or listing a filing's exhibits, is not a second
 * access path around canView() (AAK Arbitration System Audit, A-08).
 * Previously lived as a DocumentController-only private method.
 */
class DocumentAccessService
{
    public static function canView(Document $document, User $user): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        if ($user->role === 'arbitrator') {
            if ($document->visibility === 'uploader_only') {
                return false;
            }
            $arbitrator = Arbitrator::where('user_id', $user->id)->first();
            if (! $arbitrator) {
                return false;
            }

            // Mirrors CaseAccessService::canAccess() - withdrawn/reassigned
            // doesn't keep document access (AAK Arbitration System Audit, A-07).
            return $arbitrator->assignments()
                ->where('case_id', $document->case_id)
                ->whereIn('status', ['ongoing', 'completed'])
                ->exists();
        }

        // role === 'party'
        $party = Party::where('user_id', $user->id)->first();
        if (! $party) {
            return false;
        }
        if ((int) $document->uploaded_by === (int) $user->id) {
            return true;
        }

        $explicitlyShared = DocumentShare::where('document_id', $document->id)->where('party_id', $party->id)->exists();
        if ($explicitlyShared) {
            return true;
        }

        if ($document->visibility === 'shared_all_parties') {
            return $party->cases()->where('cases.id', $document->case_id)->exists();
        }

        return false;
    }
}
