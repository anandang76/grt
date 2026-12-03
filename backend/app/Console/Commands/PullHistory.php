<?php

namespace App\Console\Commands;

use App\Services\HistoryService;
use App\Support\MasterList;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Bulk-pull per-minute history from Dhan for a date range and store it (one call per symbol).
 *
 *   php artisan grt:pull-history --days=60              # master-list symbols, last 60 days
 *   php artisan grt:pull-history --symbol=EICHERMOT --days=60
 */
class PullHistory extends Command
{
    protected $signature = 'grt:pull-history {--days=60} {--symbol=}';

    protected $description = 'Bulk-pull per-minute candle history for the master-list symbols';

    public function handle(HistoryService $history): int
    {
        $days = max(1, (int) $this->option('days'));
        $to = CarbonImmutable::now('Asia/Kolkata')->addDay()->format('Y-m-d');
        $from = CarbonImmutable::now('Asia/Kolkata')->subDays($days)->format('Y-m-d');

        $symbols = $this->option('symbol') ? [strtoupper($this->option('symbol'))] : MasterList::symbols();
        if (! $symbols) {
            $this->error('No symbols (master list empty). Pass --symbol=.');
            return self::FAILURE;
        }

        $this->info("Pulling per-minute history $from .. $to for ".count($symbols).' symbol(s)…');
        $totDays = 0;
        $totBars = 0;
        foreach ($symbols as $s) {
            try {
                $r = $history->pullRange($s, $from, $to);
                $totDays += $r['days'];
                $totBars += $r['minutes'];
                $this->line(sprintf('  %-12s %3d days  %6d bars', $s, $r['days'], $r['minutes']));
            } catch (\Throwable $e) {
                $this->warn(sprintf('  %-12s FAILED: %s', $s, $e->getMessage()));
            }
        }
        $this->info("Done: $totDays day-symbol(s), $totBars bars stored.");

        return self::SUCCESS;
    }
}
