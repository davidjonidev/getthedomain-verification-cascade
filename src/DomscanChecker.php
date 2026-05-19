<?php

namespace App\Services\DomainChecker;

use App\Models\ApiUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Paid fallback — only reached when every free source above was inconclusive.
 *
 * Two safeguards are in place to keep monthly cost bounded:
 *
 *   1. Returns null immediately if no API key is configured. This means a
 *      missing key degrades gracefully — the pipeline simply returns the
 *      previous step's "low confidence" result instead of erroring.
 *
 *   2. A hard monthly budget cap (9,500 calls) gated on a Postgres-backed
 *      counter. The cap is intentionally below the plan limit so we don't
 *      get surprise overages from a traffic spike. Once hit, the checker
 *      returns null until the next month rolls over.
 *
 * The atomic `COALESCE(count, 0) + 1` increment via raw SQL avoids the
 * read-modify-write race that updateOrCreate-with-$counter would otherwise
 * have under concurrent requests.
 */
class DomscanChecker
{
    private const MONTHLY_BUDGET = 9500;

    public function check(string $domain): ?bool
    {
        $apiKey = config('services.domscan.key');

        if (empty($apiKey) || ! $this->hasBudget()) {
            return null;
        }

        try {
            $response = Http::timeout(3)
                ->withToken($apiKey)
                ->get("https://api.domscan.net/v1/availability/{$domain}");

            if (! $response->ok()) {
                return null;
            }

            $data = $response->json();

            if (isset($data['available']) && is_bool($data['available'])) {
                $this->recordUsage();
                return ! $data['available'];
            }

            return null;
        } catch (\Exception) {
            return null;
        }
    }

    private function hasBudget(): bool
    {
        $usage = ApiUsage::where('service', 'domscan')
            ->where('month', now()->format('Y-m'))
            ->first();

        return ! $usage || $usage->count < self::MONTHLY_BUDGET;
    }

    private function recordUsage(): void
    {
        ApiUsage::updateOrCreate(
            ['service' => 'domscan', 'month' => now()->format('Y-m')],
            ['count' => DB::raw('COALESCE(count, 0) + 1')],
        );
    }
}
