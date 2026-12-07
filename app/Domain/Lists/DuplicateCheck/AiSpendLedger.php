<?php

namespace App\Domain\Lists\DuplicateCheck;

use Bherila\GenAiLaravel\Usage;
use Illuminate\Support\Facades\DB;

/** What the deployment's key spent this month, against duplicate_check.monthly_budget_usd. */
final class AiSpendLedger
{
    public function underBudget(): bool
    {
        $budget = (float) config('duplicate_check.monthly_budget_usd', 0);

        return $budget > 0 && $this->spentMicros() < (int) round($budget * 1_000_000);
    }

    public function spentMicros(): int
    {
        return (int) DB::table('ai_spend')->where('month', self::month())->value('cost_micros');
    }

    public function record(Usage $usage): void
    {
        $micros = (int) ceil($usage->estimatedCostUsd(
            (float) config('duplicate_check.price_per_million.input', 0),
            (float) config('duplicate_check.price_per_million.output', 0),
        ) * 1_000_000);
        $month = self::month();
        DB::table('ai_spend')->insertOrIgnore(['month' => $month, 'cost_micros' => 0, 'requests' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_spend')->where('month', $month)->increment('cost_micros', max(0, $micros), [
            'requests' => DB::raw('requests + 1'),
            'updated_at' => now(),
        ]);
    }

    private static function month(): string
    {
        return now('UTC')->format('Y-m');
    }
}
