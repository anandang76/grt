<?php

namespace App\Console\Commands;

use App\Services\DhanClient;
use App\Services\HistoryService;
use App\Support\MasterList;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Pull per-minute history for the master-list symbols' nearest futures contracts (Dec, Jan, …) and
 * store each in its own candles_<symbol>fut<mon> table (same schema, UT-Bot flags computed).
 * Expired contracts (e.g. Nov) are no longer in the scrip master, so can't be fetched.
 *
 *   php artisan grt:pull-futures --days=62 --months=2
 */
class PullFutures extends Command
{
    protected $signature = 'grt:pull-futures {--days=62} {--months=2} {--csv=}';

    protected $description = 'Pull per-minute futures history (Dec/Jan/…) for the master-list symbols';

    private const CSV = 'https://images.dhan.co/api-data/api-scrip-master.csv';

    public function handle(HistoryService $history): int
    {
        $days = max(1, (int) $this->option('days'));
        $months = max(1, (int) $this->option('months'));
        $to = CarbonImmutable::now('Asia/Kolkata')->addDay()->format('Y-m-d');
        $from = CarbonImmutable::now('Asia/Kolkata')->subDays($days)->format('Y-m-d');
        $today = CarbonImmutable::now('Asia/Kolkata')->format('Y-m-d');

        // Futures custom-symbol prefix -> our master symbol.
        $master = MasterList::symbols();
        if (! $master) {
            $this->error('Master list empty.');
            return self::FAILURE;
        }
        $allow = [];
        foreach ($master as $s) {
            $allow[$s === 'NIFTY 50' ? 'NIFTY' : $s] = $s;
        }

        $csv = $this->option('csv');
        if (! $csv) {
            $csv = tempnam(sys_get_temp_dir(), 'scrip');
            $this->info('Downloading scrip master…');
            if (! Http::timeout(180)->sink($csv)->get(self::CSV)->ok()) {
                $this->error('Scrip master download failed.');
                return self::FAILURE;
            }
        }

        // Collect FUT contracts for our symbols, keyed by (symbol, expiry), preferring NSE > MCX > BSE.
        $pref = ['NSE_FNO' => 3, 'MCX_COMM' => 2, 'BSE_FNO' => 1];
        $byMonth = []; // ourSymbol => [YYYY-MM => contract]  (NSE/BSE share a month, keep NSE)
        $fh = fopen($csv, 'r');
        fgetcsv($fh);
        while (($row = fgetcsv($fh)) !== false) {
            [$exch, , $secId, $inst, , , , $custom, $expiry] = array_pad($row, 16, '');
            if ($inst !== 'FUTSTK' && $inst !== 'FUTIDX' && $inst !== 'FUTCOM') {
                continue;
            }
            $u = strtoupper(strtok($custom, ' '));
            if (! isset($allow[$u])) {
                continue;
            }
            $exp = substr($expiry, 0, 10);
            if ($exp < $today) {
                continue; // expired — not fetchable
            }
            $segment = $exch === 'NSE' ? 'NSE_FNO' : ($exch === 'MCX' ? 'MCX_COMM' : ($exch === 'BSE' ? 'BSE_FNO' : null));
            if (! $segment) {
                continue;
            }
            $our = $allow[$u];
            $month = substr($exp, 0, 7); // YYYY-MM
            $c = ['secId' => $secId, 'segment' => $segment, 'instrument' => $inst, 'expiry' => $exp];
            if (! isset($byMonth[$our][$month]) || $pref[$segment] > $pref[$byMonth[$our][$month]['segment']]) {
                $byMonth[$our][$month] = $c;
            }
        }
        fclose($fh);
        if (! $this->option('csv')) {
            @unlink($csv);
        }

        $this->info("Pulling futures $from .. $to (nearest $months expiries each)…");
        $totBars = 0;
        foreach ($master as $sym) {
            $contracts = $byMonth[$sym] ?? [];
            ksort($contracts); // by month asc
            $contracts = array_slice($contracts, 0, $months, true);
            if (! $contracts) {
                $this->warn(sprintf('  %-12s no futures found', $sym));
                continue;
            }
            foreach ($contracts as $exp => $c) {
                $mon = strtolower(CarbonImmutable::parse($exp)->format('M')); // dec, jan
                $syn = "$sym FUT $mon";
                try {
                    $bars = app(DhanClient::class)->intradayRangeFor($c['secId'], $c['segment'], $c['instrument'], $from, $to);
                    $byDate = [];
                    foreach ($bars as $b) {
                        $byDate[substr($b['ts'], 0, 10)][] = $b;
                    }
                    $d = 0;
                    $n = 0;
                    foreach ($byDate as $date => $dayBars) {
                        $r = $history->storeDay($syn, $date, $dayBars);
                        if ($r['minutes'] > 0) {
                            $d++;
                            $n += $r['minutes'];
                        }
                    }
                    $totBars += $n;
                    $this->line(sprintf('  %-16s exp %s  %3d days  %6d bars  -> %s', $syn, $exp, $d, $n, \App\Support\CandleTable::name($syn)));
                } catch (\Throwable $e) {
                    $this->warn(sprintf('  %-16s FAILED: %s', $syn, $e->getMessage()));
                }
            }
        }
        $this->info("Done: $totBars futures bars stored.");

        return self::SUCCESS;
    }
}
