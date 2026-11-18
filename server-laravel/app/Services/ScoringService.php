<?php

namespace App\Services;

use App\Models\ArbitrationCase;
use App\Models\Arbitrator;
use App\Models\ArbitratorScoreHistory;
use App\Models\CaseUpdate;
use Illuminate\Support\Facades\DB;

class ScoringService
{
    private const WEIGHT_RESPONSIVENESS = 0.45;

    private const WEIGHT_OUTCOME = 0.4;

    private const WEIGHT_WORKLOAD = 0.15;

    private const NEUTRAL_BASELINE = 70;

    private const MIN_CASES_FOR_REAL_SCORE = 3;

    private const ROLLING_WINDOW = 10; // most recent N score-history rows feed the displayed score

    /**
     * Recalculates and persists an arbitrator's score after one of their
     * cases closes. $triggeringCaseId is recorded on the
     * arbitrator_score_history row for traceability but the score itself is
     * computed from the arbitrator's full assignment history (bounded to a
     * rolling window - see ROLLING_WINDOW).
     *
     * @return array{score: float, responsivenessScore: float, outcomeScore: float, workloadScore: float}
     */
    public static function recalculate(int $arbitratorId, int $triggeringCaseId): array
    {
        return DB::transaction(fn () => self::doRecalculate($arbitratorId, $triggeringCaseId));
    }

    /**
     * The read-modify-write on cases_closed_count below only ever races two
     * completions of the *same* arbitrator's assignments landing at the
     * exact same instant - rare, but not impossible under concurrent staff
     * actions. lockForUpdate() holds the row for the whole recalculation so
     * a second concurrent call blocks until the first commits, instead of
     * both reading the same starting count and one increment getting lost.
     */
    private static function doRecalculate(int $arbitratorId, int $triggeringCaseId): array
    {
        $arbitrator = Arbitrator::where('id', $arbitratorId)->lockForUpdate()->firstOrFail();

        $allAssignments = $arbitrator->assignments()->with('case:id,outcome,award_challenged,award_challenge_resolution')->get();

        $completedAssignments = $allAssignments->filter(fn ($a) => $a->status === 'completed' && $a->completed_at !== null);
        // 'recused' is deliberately excluded here (and from the workload
        // denominator below): stepping back once a conflict surfaces is the
        // responsible action, not a workload failure, so it shouldn't count
        // against the arbitrator at all - as if the assignment had never
        // been made (AAK Arbitration System Audit, A-18).
        $withdrawnOrReassigned = $allAssignments->filter(fn ($a) => in_array($a->status, ['withdrawn', 'reassigned', 'removed'], true));

        $responsivenessScore = $completedAssignments->isEmpty()
            ? self::NEUTRAL_BASELINE
            : self::average($completedAssignments->map(fn ($a) => self::responsivenessScoreForAssignment($a))->all());

        $outcomeScore = $completedAssignments->isEmpty()
            ? self::NEUTRAL_BASELINE
            : self::average($completedAssignments->map(fn ($a) => self::outcomeScoreForCase($a->case))->all());

        $settledCount = $completedAssignments->count() + $withdrawnOrReassigned->count();
        $workloadScore = $settledCount === 0 ? 100 : ($completedAssignments->count() / $settledCount) * 100;

        $rawScore = self::WEIGHT_RESPONSIVENESS * $responsivenessScore
            + self::WEIGHT_OUTCOME * $outcomeScore
            + self::WEIGHT_WORKLOAD * $workloadScore;

        $newCasesClosedCount = $arbitrator->cases_closed_count + 1;

        ArbitratorScoreHistory::create([
            'arbitrator_id' => $arbitratorId,
            'case_id' => $triggeringCaseId,
            'score' => self::round2($rawScore),
            'responsiveness_component' => self::round2($responsivenessScore),
            'outcome_component' => self::round2($outcomeScore),
            'workload_component' => self::round2($workloadScore),
        ]);

        $displayedScore = (float) $arbitrator->score;
        if ($newCasesClosedCount >= self::MIN_CASES_FOR_REAL_SCORE) {
            $recentHistory = ArbitratorScoreHistory::where('arbitrator_id', $arbitratorId)
                ->orderByDesc('calculated_at')
                ->take(self::ROLLING_WINDOW)
                ->pluck('score');
            $displayedScore = self::round2(self::average($recentHistory->map(fn ($s) => (float) $s)->all()));
        }

        $arbitrator->update([
            'cases_closed_count' => $newCasesClosedCount,
            'score' => $displayedScore,
            'score_updated_at' => now(),
        ]);

        return [
            'score' => $displayedScore,
            'responsivenessScore' => $responsivenessScore,
            'outcomeScore' => $outcomeScore,
            'workloadScore' => $workloadScore,
        ];
    }

    /**
     * Corrects a case's already-recorded score history after its award
     * challenge is resolved - a challenge is typically raised and decided
     * after the case concluded (and was already scored, via recalculate()
     * above, under the "not yet resolved" treatment). This updates that
     * same history row in place and recomputes the arbitrator's displayed
     * rolling score from the corrected value; it never appends a new
     * history row or touches cases_closed_count, since the case was
     * already counted once, at conclusion (AAK Arbitration System Audit, A-18).
     *
     * @return array{score: float, responsivenessScore: float, outcomeScore: float, workloadScore: float}|null null if there's no original history row to correct (shouldn't happen for a case concluded through the normal flow)
     */
    public static function rescoreAfterChallengeResolution(int $arbitratorId, int $caseId): ?array
    {
        return DB::transaction(function () use ($arbitratorId, $caseId) {
            $arbitrator = Arbitrator::where('id', $arbitratorId)->lockForUpdate()->firstOrFail();

            $history = ArbitratorScoreHistory::where('arbitrator_id', $arbitratorId)->where('case_id', $caseId)->first();
            if (! $history) {
                return null;
            }

            $case = ArbitrationCase::find($caseId);
            $correctedOutcomeScore = $case ? self::outcomeScoreForCase($case) : (float) $history->outcome_component;

            $correctedRawScore = self::WEIGHT_RESPONSIVENESS * (float) $history->responsiveness_component
                + self::WEIGHT_OUTCOME * $correctedOutcomeScore
                + self::WEIGHT_WORKLOAD * (float) $history->workload_component;

            $history->update([
                'outcome_component' => self::round2($correctedOutcomeScore),
                'score' => self::round2($correctedRawScore),
            ]);

            $displayedScore = (float) $arbitrator->score;
            if ($arbitrator->cases_closed_count >= self::MIN_CASES_FOR_REAL_SCORE) {
                $recentHistory = ArbitratorScoreHistory::where('arbitrator_id', $arbitratorId)
                    ->orderByDesc('calculated_at')
                    ->take(self::ROLLING_WINDOW)
                    ->pluck('score');
                $displayedScore = self::round2(self::average($recentHistory->map(fn ($s) => (float) $s)->all()));
            }

            $arbitrator->update(['score' => $displayedScore, 'score_updated_at' => now()]);

            return [
                'score' => $displayedScore,
                'responsivenessScore' => (float) $history->responsiveness_component,
                'outcomeScore' => $correctedOutcomeScore,
                'workloadScore' => (float) $history->workload_component,
            ];
        });
    }

    /**
     * Measures whether the arbitrator kept parties/staff informed while the
     * case was open - not whether the case itself finished quickly, which
     * often depends on factors outside their control (party delays, case
     * complexity). A case that wrapped up within one update cycle needs no
     * update history to judge fairly; a longer case is judged on how close
     * its actual update cadence came to the target.
     */
    private static function responsivenessScoreForAssignment($assignment): float
    {
        if (! $assignment->completed_at) {
            return 100; // shouldn't happen for a "completed" filter, but stay safe
        }

        $targetDays = max(1, (int) config('app.case_update_target_days'));
        $durationDays = $assignment->assigned_at->diffInDays($assignment->completed_at);

        if ($durationDays <= $targetDays) {
            return 100;
        }

        $updateCount = CaseUpdate::where('case_id', $assignment->case_id)
            ->whereBetween('created_at', [$assignment->assigned_at, $assignment->completed_at])
            ->count();

        if ($updateCount === 0) {
            return 30;
        }

        $expectedUpdates = max(1, (int) floor($durationDays / $targetDays));
        $ratio = $updateCount / $expectedUpdates;

        if ($ratio >= 1) {
            return 100;
        }
        if ($ratio >= 0.5) {
            return 70;
        }

        return 40;
    }

    private static function outcomeScoreForCase($case): float
    {
        return match ($case->outcome) {
            'award_issued' => self::awardOutcomeScore($case),
            'settled' => 85,
            'withdrawn' => 60,
            default => 70, // outcome not recorded yet - neutral, shouldn't normally happen at recalculation time
        };
    }

    /**
     * A challenge being filed isn't a finding against the arbitrator - only
     * one actually upheld is. Null and 'pending' both score as unchallenged
     * until a resolution says otherwise, so a case doesn't get penalized
     * the moment a challenge is filed and only corrected later if it's
     * dismissed (AAK Arbitration System Audit, A-18) - see
     * rescoreAfterChallengeResolution() for the correction itself.
     */
    private static function awardOutcomeScore($case): float
    {
        if (! $case->award_challenged) {
            return 100;
        }

        return $case->award_challenge_resolution === 'upheld' ? 40 : 100;
    }

    private static function average(array $values): float
    {
        return count($values) === 0 ? 0 : array_sum($values) / count($values);
    }

    private static function round2(float $value): float
    {
        return round($value, 2);
    }
}
