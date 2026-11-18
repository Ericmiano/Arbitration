<?php

namespace Tests\Unit;

use App\Services\SlaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * sla_config has no write path in the app (DB-admin only), so SlaService
 * now caches it (1-hour TTL) instead of re-querying on every case intake
 * and tribunal formation. This just confirms the cached path still returns
 * the right tier/due-date, including on a second call (the cache hit).
 */
class SlaServiceCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_tier_derivation_is_correct_and_stable_across_repeated_calls(): void
    {
        $this->assertSame('simple', SlaService::deriveTier(1000000, 'KES'));
        $this->assertSame('standard', SlaService::deriveTier(10000000, 'KES'));
        $this->assertSame('complex', SlaService::deriveTier(60000000, 'KES'));

        // Second call per tier exercises the cached path, not a fresh query.
        $this->assertSame('simple', SlaService::deriveTier(1000000, 'KES'));
        $this->assertSame('complex', SlaService::deriveTier(60000000, 'KES'));
    }

    public function test_due_date_is_computed_from_the_tiers_target_days(): void
    {
        $from = Carbon::parse('2026-01-01');

        $due = SlaService::computeDueDate('standard', 'KES', $from);

        $this->assertSame('2026-04-11', $due->toDateString());
    }

    public function test_an_unknown_currency_throws_rather_than_silently_matching(): void
    {
        $this->expectException(\RuntimeException::class);

        SlaService::deriveTier(1000000, 'USD');
    }
}
