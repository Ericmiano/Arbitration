<?php

namespace App\Services;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\User;

class CaseAccessService
{
    private const STAFF_ROLES = ['admin', 'registrar', 'staff'];

    // An arbitrator keeps case access while actually serving (ongoing) or
    // after properly finishing (completed). 'withdrawn' and 'reassigned'
    // mean they stopped being involved before that - access doesn't
    // outlive the appointment that justified it (AAK Arbitration System
    // Audit, A-07). A former arbitrator who genuinely needs a retained
    // record is a separate, explicitly-granted scope, not this one.
    private const ACTIVE_ARBITRATOR_ASSIGNMENT_STATUSES = ['ongoing', 'completed'];

    /** Whether the session user has any visibility into this case at all. */
    public static function canAccess(int $caseId, User $user): bool
    {
        if (in_array($user->role, self::STAFF_ROLES, true)) {
            return true;
        }

        if ($user->role === 'arbitrator') {
            $arbitrator = Arbitrator::where('user_id', $user->id)->first();
            if (! $arbitrator) {
                return false;
            }

            return $arbitrator->assignments()
                ->where('case_id', $caseId)
                ->whereIn('status', self::ACTIVE_ARBITRATOR_ASSIGNMENT_STATUSES)
                ->exists();
        }

        // role === 'party'
        return $user->party?->cases()->where('cases.id', $caseId)->exists() ?? false;
    }

    /** Every case id the session user has any visibility into - used by cross-case list views (documents, hearings). */
    public static function accessibleCaseIds(User $user): array
    {
        if (in_array($user->role, self::STAFF_ROLES, true)) {
            return ArbitrationCase::pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        if ($user->role === 'arbitrator') {
            $arbitrator = Arbitrator::where('user_id', $user->id)->first();
            if (! $arbitrator) {
                return [];
            }

            return $arbitrator->assignments()
                ->whereIn('status', self::ACTIVE_ARBITRATOR_ASSIGNMENT_STATUSES)
                ->pluck('case_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        // role === 'party'
        $party = $user->party;
        if (! $party) {
            return [];
        }

        return $party->cases()->pluck('cases.id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
