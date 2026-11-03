<?php

namespace Tests\Feature;

use App\Models\Arbitrator;
use App\Models\ArbitrationCase;
use App\Models\ArbitratorScoreHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * GET /arbitrators/:id now includes scoreHistory - the per-case
 * responsiveness/outcome/workload breakdown behind the displayed score
 * (ArbitratorDetail.tsx's "score breakdown" section). Capped at the last 10
 * entries to match the exact window ScoringService averages into that score.
 */
class ArbitratorScoreHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(): User
    {
        return User::create([
            'email' => 'staff-'.uniqid().'@test.local',
            'password_hash' => Hash::make('CorrectHorse1!'),
            'role' => 'staff',
            'status' => 'active',
        ]);
    }

    public function test_score_history_is_included_newest_first_and_capped_at_ten(): void
    {
        $staff = $this->makeStaff();
        $arbitrator = Arbitrator::create([
            'user_id' => $this->makeStaff()->id, 'full_name' => 'Arb', 'status' => 'active', 'joined_at' => now()->subYears(2),
        ]);

        for ($i = 0; $i < 13; $i++) {
            $case = ArbitrationCase::create([
                'case_number' => 'AAK/TEST/'.uniqid(), 'dispute_value' => 100000, 'currency' => 'KES',
                'category' => 'construction', 'description' => 'd', 'basis' => 'contractual_clause',
                'sla_tier' => 'simple', 'status' => 'concluded', 'created_by' => $staff->id,
            ]);
            ArbitratorScoreHistory::create([
                'arbitrator_id' => $arbitrator->id, 'case_id' => $case->id, 'score' => 70 + $i,
                'responsiveness_component' => 80, 'outcome_component' => 70, 'workload_component' => 60,
                'calculated_at' => now()->subDays(13 - $i),
            ]);
        }

        $response = $this->actingAs($staff)->getJson("/api/arbitrators/{$arbitrator->id}")->assertStatus(200);

        $history = $response->json('score_history');
        $this->assertCount(10, $history);
        // Newest (highest score, 82, assigned last) comes first.
        $this->assertSame('82.00', $history[0]['score']);
        $this->assertNotNull($history[0]['case']['case_number']);
    }

    public function test_score_history_is_an_empty_array_for_an_arbitrator_with_no_closed_cases(): void
    {
        $staff = $this->makeStaff();
        $arbitrator = Arbitrator::create([
            'user_id' => $this->makeStaff()->id, 'full_name' => 'New Arb', 'status' => 'active', 'joined_at' => now(),
        ]);

        $response = $this->actingAs($staff)->getJson("/api/arbitrators/{$arbitrator->id}")->assertStatus(200);

        $this->assertSame([], $response->json('score_history'));
    }
}
