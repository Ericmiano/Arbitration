<?php

namespace App\Http\Controllers;

use App\Models\ArbitrationCase;
use App\Models\ArbitratorScoreHistory;
use App\Models\Assignment;
use App\Models\CaseTribunal;
use App\Services\AuditService;
use App\Services\CaseAccessService;
use App\Services\CaseTimelineService;
use App\Services\ScoringService;
use App\Support\Ids;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a case once its tribunal has decided it: concluding (dissolve the
 * tribunal, complete assignments, score every member) and later recording
 * how any award challenge was resolved. Split out of TribunalController,
 * which handles forming the tribunal.
 */
class CaseConclusionController extends Controller
{
    /**
     * Concludes the case: dissolves the tribunal, completes every active
     * member's assignment, and recalculates every member's score - not
     * just one arbitrator's, since a panel decides collectively.
     */
    public function conclude(Request $request, string $caseId): JsonResponse
    {
        $id = Ids::parse($caseId);
        try {
            $data = $request->validate([
                'outcome' => ['required', 'in:award_issued,settled,withdrawn'],
                'outcomeDetail' => ['nullable', 'string', 'max:5000'],
                'awardChallenged' => ['nullable', 'boolean'],
            ]);
        } catch (ValidationException) {
            $data = null;
        }
        if ($id === null || $data === null) {
            return response()->json(['error' => 'A valid outcome is required'], 400);
        }

        // Locked for the whole operation - a second concurrent conclude()
        // for this case blocks here until the first commits, then re-reads
        // status as 'concluded' below instead of both racing through on the
        // same 'ongoing' read (AAK Arbitration System Audit, A-10).
        return DB::transaction(function () use ($id, $data, $request) {
            $case = ArbitrationCase::where('id', $id)->lockForUpdate()->first();
            $user = Auth::user();
            // Before any status branch: the idempotent-repeat path below
            // returns arbitrator scores, so it must never be reachable by a
            // user with no access to this case (pentest, Nov 2026).
            if (! $case || ! CaseAccessService::canAccess($id, $user)) {
                return response()->json(['error' => 'Case not found'], 404);
            }
            if ($case->status !== 'ongoing') {
                // A repeat of the same request that already succeeded gets
                // back the result it produced, not a confusing error - the
                // scores already computed are still on record per-arbitrator.
                // Parties never see internal scores.
                if ($case->status === 'concluded' && ($user->isStaff() || $user->role === 'arbitrator')) {
                    $existing = $this->existingConclusionScores($id);
                    if ($existing !== null) {
                        return response()->json(['message' => 'Case concluded', 'scores' => $existing]);
                    }
                }

                return response()->json(['error' => 'Case is not ongoing'], 400);
            }

            $tribunal = CaseTribunal::where('case_id', $id)->where('status', 'constituted')->with('activeMembers.arbitrator')->first();
            if (! $tribunal) {
                return response()->json(['error' => 'No constituted tribunal found for this case'], 400);
            }

            $isOwningArbitrator = $user->role === 'arbitrator'
                && $tribunal->activeMembers->contains(fn ($m) => (int) $m->arbitrator->user_id === (int) $user->id);
            if (! Auth::user()->isStaff() && ! $isOwningArbitrator) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            $now = now();
            $memberArbitratorIds = $tribunal->activeMembers->pluck('arbitrator_id')->all();

            Assignment::where('case_id', $case->id)
                ->whereIn('arbitrator_id', $memberArbitratorIds)
                ->where('status', 'ongoing')
                ->update(['status' => 'completed', 'completed_at' => $now]);

            $tribunal->update(['status' => 'dissolved', 'dissolved_at' => $now]);

            $case->update([
                'status' => 'concluded',
                'concluded_at' => $now,
                'outcome' => $data['outcome'],
                'outcome_detail' => $data['outcomeDetail'] ?? null,
                'award_challenged' => $data['awardChallenged'] ?? false,
                'award_challenge_resolution' => ($data['awardChallenged'] ?? false) ? 'pending' : null,
            ]);

            // Inside the same transaction as the case/tribunal/assignment
            // writes - a scoring failure for any member now rolls the whole
            // conclusion back (the case stays 'ongoing', safely retryable)
            // instead of leaving the case concluded with partial scores and
            // no audit trail for the rest.
            $scores = [];
            foreach ($memberArbitratorIds as $arbitratorId) {
                $scores[] = ScoringService::recalculate((int) $arbitratorId, $id);
            }

            AuditService::log(Auth::id(), 'case_concluded', 'case', $id, ['outcome' => $data['outcome'], 'memberCount' => count($memberArbitratorIds)], $request->ip());
            CaseTimelineService::statusChanged(
                $id, 'ongoing', 'concluded', Auth::id(),
                eventTitle: 'Case concluded: '.str_replace('_', ' ', $data['outcome']),
            );

            return response()->json(['message' => 'Case concluded', 'scores' => $scores]);
        });
    }

    /**
     * Reconstructs conclude()'s scores response from arbitrator_score_history
     * for an already-concluded case, for the idempotent-repeat path above.
     * 'score' comes from the arbitrator's live score, not the history row's
     * own `score` column - that column holds this one case's raw weighted
     * component (what recalculate() calls $rawScore), which only equals the
     * actually-displayed/persisted score once an arbitrator has enough
     * closed cases for the rolling average to apply; below that threshold
     * recalculate() returns the neutral baseline instead, and that's what a
     * repeat of the same request must still report. Null if nothing was
     * recorded (shouldn't happen for a case concluded through this method,
     * but stay safe).
     */
    private function existingConclusionScores(int $caseId): ?array
    {
        $rows = ArbitratorScoreHistory::where('case_id', $caseId)->with('arbitrator')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        return $rows->map(fn (ArbitratorScoreHistory $h) => [
            'score' => (float) $h->arbitrator->score,
            'responsivenessScore' => (float) $h->responsiveness_component,
            'outcomeScore' => (float) $h->outcome_component,
            'workloadScore' => (float) $h->workload_component,
        ])->all();
    }

    /**
     * Records how a filed award challenge was actually decided - staff
     * only, since this reflects a real procedural/legal outcome, not
     * something self-reported. Corrects every tribunal member's already-
     * recorded score for this case (ScoringService::
     * rescoreAfterChallengeResolution()) rather than treating "challenge
     * filed" itself as the finding (AAK Arbitration System Audit, A-18).
     */
    public function recordAwardChallengeResolution(Request $request, string $caseId): JsonResponse
    {
        $id = Ids::parse($caseId);
        try {
            $data = $request->validate(['resolution' => ['required', 'in:upheld,dismissed']]);
        } catch (ValidationException) {
            return response()->json(['error' => 'resolution must be "upheld" or "dismissed"'], 400);
        }
        if ($id === null) {
            return response()->json(['error' => 'Invalid case id'], 400);
        }

        $case = ArbitrationCase::find($id);
        if (! $case || $case->status !== 'concluded' || $case->outcome !== 'award_issued' || ! $case->award_challenged) {
            return response()->json(['error' => 'This case has no award challenge to resolve'], 400);
        }
        if (in_array($case->award_challenge_resolution, ['upheld', 'dismissed'], true)) {
            return response()->json(['error' => 'This challenge has already been resolved'], 400);
        }

        $case->update(['award_challenge_resolution' => $data['resolution']]);

        // Every member of the tribunal that decided the case, not just one -
        // a panel decides collectively, same reasoning as conclude() itself.
        $memberArbitratorIds = Assignment::where('case_id', $id)->where('status', 'completed')->pluck('arbitrator_id');
        $scores = [];
        foreach ($memberArbitratorIds as $arbitratorId) {
            $result = ScoringService::rescoreAfterChallengeResolution((int) $arbitratorId, $id);
            if ($result !== null) {
                $scores[] = $result;
            }
        }

        AuditService::log(Auth::id(), 'award_challenge_resolved', 'case', $id, ['resolution' => $data['resolution']], $request->ip());
        CaseTimelineService::log($id, 'award_challenge_resolved', Auth::id(), 'Award challenge '.$data['resolution'], referenceType: 'case', referenceId: $id);

        return response()->json(['message' => 'Award challenge '.$data['resolution'], 'scores' => $scores]);
    }
}
