<?php

namespace App\Services;

use App\Models\Arbitrator;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\Party;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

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

    /**
     * The SQL form of canView() above, for listings that need to filter and
     * paginate in the database rather than load a batch and discard rows
     * in PHP - the document register previously did exactly that: a flat
     * limit(500) before canView() was applied, so hidden documents could
     * consume the whole page and a real page count never reflected what
     * the caller could actually see (AAK Arbitration System Audit, A-17).
     * Keep this in sync with canView() - same rules, SQL instead of PHP.
     */
    public static function scopeVisible(Builder $query, User $user): Builder
    {
        if ($user->isStaff()) {
            return $query;
        }

        if ($user->role === 'arbitrator') {
            $arbitrator = Arbitrator::where('user_id', $user->id)->first();
            if (! $arbitrator) {
                return $query->whereRaw('1 = 0');
            }

            // A real correlated subquery (no ->pluck() pre-fetch) - one
            // query total, not one plus a round trip per caller.
            return $query->where('visibility', '!=', 'uploader_only')
                ->whereIn('case_id', $arbitrator->assignments()->whereIn('status', ['ongoing', 'completed'])->select('case_id'));
        }

        // role === 'party'
        $party = Party::where('user_id', $user->id)->first();
        if (! $party) {
            return $query->whereRaw('1 = 0');
        }
        $partyCaseIds = $party->cases()->select('cases.id');
        $sharedDocumentIds = DocumentShare::where('party_id', $party->id)->select('document_id');

        return $query->where(function (Builder $q) use ($user, $sharedDocumentIds, $partyCaseIds) {
            $q->where('uploaded_by', $user->id)
                ->orWhereIn('id', $sharedDocumentIds)
                ->orWhere(function (Builder $q2) use ($partyCaseIds) {
                    $q2->where('visibility', 'shared_all_parties')->whereIn('case_id', $partyCaseIds);
                });
        });
    }

    /**
     * Separate from canView(): being able to see a document is not the
     * same as being authorized to replace it. Only the original uploader
     * or staff may push a new version - a party with explicit/blanket
     * view access to someone else's evidence could otherwise silently
     * replace it (AAK Arbitration System Audit, A-03).
     */
    public static function canUploadNewVersion(Document $document, User $user): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        return (int) $document->uploaded_by === (int) $user->id;
    }
}
