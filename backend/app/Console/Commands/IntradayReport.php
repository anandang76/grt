<?php

namespace App\Console\Commands;

use App\Support\CandleTable;
use App\Support\UtBot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Intraday long-only report: buy QTY shares on a BUY signal, sell on a SELL signal, flat at EOD.
 * Signal = UT Bot on the underlying at the chosen timeframe. One trading day at a time, no carry.
 *
 *   php artisan grt:intraday-report TMPV --days=30 --qty=50 --tf=5
 */
class IntradayReport extends Command
{
    protected $signature = 'grt:intraday-report {symbol=TMPV} {--days=30} {--qty=50} {--tf=5} {--charge=0}
        {--signal=utbot : utbot|trend} {--fast=9} {--slow=21} {--band=0.0015}';

    protected $description = 'Intraday long-only buy/sell-on-signal report for one script';

    public function handle(): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $days = (int) $this->option('days');
        $qty = (int) $this->option('qty');
        $tf = max(1, (int) $this->option('tf'));
        $charge = (int) $this->option('charge');
        $signal = (string) $this->option('signal');
        $fast = (int) $this->option('fast');
        $slow = max($fast + 1, (int) $this->option('slow'));
        $band = (float) $this->option('band');
        $table = CandleTable::name($symbol);
        if (! Schema::hasTable($table)) {
            $this->error("No data for $symbol.");
            return self::FAILURE;
        }

        $dates = DB::table($table)->distinct()->orderByDesc('trade_date')->limit($days)->pluck('trade_date')->sort()->values();
        if ($dates->isEmpty()) {
            $this->error('No dates.');
            return self::FAILURE;
        }

        $sigDesc = $signal === 'trend'
            ? sprintf('%dm trend filter (EMA %d/%d, band %.2f%%) — long only in an up-trend, flat in chop', $tf, $fast, $slow, $band * 100)
            : sprintf('%dm UT-Bot signal · buy on BUY, sell on SELL', $tf);
        $this->info(sprintf('%s · intraday LONG-ONLY · %d shares · %s · flat at EOD · %d days (%s..%s)',
            $symbol, $qty, $sigDesc, $dates->count(), $dates->first(), $dates->last()));
        $this->line(str_repeat('─', 78));
        $this->line(sprintf('%-11s %-16s %-16s %5s %12s %-10s', 'DATE', 'BUY (time@price)', 'SELL (time@price)', 'QTY', 'P&L', 'EXIT'));

        $grand = 0.0;
        $trades = 0;
        $wins = 0;
        $best = ['d' => '', 'p' => -INF];
        $worst = ['d' => '', 'p' => INF];

        foreach ($dates as $date) {
            [$dayTrades, $dayPnl] = $this->simDay($table, $date, $qty, $tf, $signal, $fast, $slow, $band);
            foreach ($dayTrades as $t) {
                $grand += $t['pnl'];
                $trades++;
                if ($t['pnl'] > 0) {
                    $wins++;
                }
                $this->line(sprintf('%-11s %-16s %-16s %5d %12s %-10s', $date, $t['buyT'].'@'.number_format($t['buy'], 2), $t['sellT'].'@'.number_format($t['sell'], 2), $qty, $this->rs($t['pnl']), $t['exit']));
            }
            if (! $dayTrades) {
                $this->line(sprintf('%-11s   no signal trades', $date));
            } else {
                $this->line(sprintf('%-11s %-50s %12s', '', '  day total ('.count($dayTrades).' trade'.(count($dayTrades) === 1 ? '' : 's').')', $this->rs($dayPnl)));
            }
            if ($dayPnl > $best['p']) {
                $best = ['d' => $date, 'p' => $dayPnl];
            }
            if ($dayPnl < $worst['p']) {
                $worst = ['d' => $date, 'p' => $dayPnl];
            }
        }

        $this->line(str_repeat('─', 78));
        $net = $grand - $trades * $charge;
        $this->info(sprintf('TOTAL  %d trades · win %d%% · GROSS P&L %s%s', $trades, $trades ? round($wins / $trades * 100) : 0, $this->rs($grand), $charge ? ' · NET '.$this->rs($net) : ''));
        $this->line(sprintf('Best day %s %s · Worst day %s %s · Avg/day %s',
            $best['d'], $this->rs(max($best['p'], 0) === 0 && $best['p'] < 0 ? $best['p'] : $best['p']), $worst['d'], $this->rs($worst['p']), $this->rs($dates->count() ? $grand / $dates->count() : 0)));

        return self::SUCCESS;
    }

    /** @return array{0:array,1:float} day trades + day pnl */
    private function simDay(string $table, string $date, int $qty, int $tf, string $signal = 'utbot', int $fast = 9, int $slow = 21, float $band = 0.0015): array
    {
        $warmFrom = CarbonImmutable::parse($date)->subDays(5)->format('Y-m-d');
        $rows = DB::table($table)->where('trade_date', '>=', $warmFrom)->where('trade_date', '<=', $date)->orderBy('ts')->get();

        // Resample to tf-minute bars.
        $bars = [];
        $cur = null;
        $sec = $tf * 60;
        foreach ($rows as $r) {
            $epoch = CarbonImmutable::parse($r->ts, 'Asia/Kolkata')->timestamp;
            $bucket = intdiv($epoch, $sec);
            if (! $cur || $cur['b'] !== $bucket) {
                if ($cur) {
                    $bars[] = $cur;
                }
                $cur = ['b' => $bucket, 'epoch' => $bucket * $sec, 'date' => substr($r->ts, 0, 10), 'open' => (float) $r->open, 'high' => (float) $r->high, 'low' => (float) $r->low, 'close' => (float) $r->close, 'volume' => (int) $r->volume];
            } else {
                $cur['high'] = max($cur['high'], (float) $r->high);
                $cur['low'] = min($cur['low'], (float) $r->low);
                $cur['close'] = (float) $r->close;
            }
        }
        if ($cur) {
            $bars[] = $cur;
        }

        $hm = fn ($e) => gmdate('H:i', $e + 19800);
        $trades = [];
        $dayPnl = 0.0;
        $holding = false;
        $buy = 0.0;
        $buyT = '';
        $lastClose = null;
        $lastEpoch = null;

        // Trend-filter signal: long only while the up-trend is real (EMA sep > band); flat otherwise.
        if ($signal === 'trend') {
            $closes = array_column($bars, 'close');
            $ef = $this->ema($closes, $fast);
            $es = $this->ema($closes, $slow);
            foreach ($bars as $i => $b) {
                if ($b['date'] !== $date) {
                    continue;
                }
                $lastClose = $b['close'];
                $lastEpoch = $b['epoch'];
                $wantLong = ($ef[$i] - $es[$i]) / $b['close'] > $band;
                if ($wantLong && ! $holding) {
                    $holding = true;
                    $buy = $b['close'];
                    $buyT = $hm($b['epoch']);
                } elseif (! $wantLong && $holding) {
                    $pnl = ($b['close'] - $buy) * $qty;
                    $trades[] = ['buy' => $buy, 'buyT' => $buyT, 'sell' => $b['close'], 'sellT' => $hm($b['epoch']), 'pnl' => $pnl, 'exit' => 'trend end'];
                    $dayPnl += $pnl;
                    $holding = false;
                }
            }
            if ($holding && $lastClose !== null) {
                $pnl = ($lastClose - $buy) * $qty;
                $trades[] = ['buy' => $buy, 'buyT' => $buyT, 'sell' => $lastClose, 'sellT' => $hm($lastEpoch), 'pnl' => $pnl, 'exit' => 'EOD'];
                $dayPnl += $pnl;
            }
            return [$trades, $dayPnl];
        }

        $bars = UtBot::compute($bars, 1, 10);
        $prevPos = 0;

        foreach ($bars as $b) {
            if ($b['date'] !== $date) {               // warmup — track signal only
                if ($b['position'] !== 0) {
                    $prevPos = $b['position'];
                }
                continue;
            }
            $pos = $b['position'];
            $lastClose = $b['close'];
            $lastEpoch = $b['epoch'];
            if ($pos === 1 && $prevPos !== 1 && ! $holding) {       // BUY signal → buy
                $holding = true;
                $buy = $b['close'];
                $buyT = $hm($b['epoch']);
            } elseif ($pos === -1 && $holding) {                     // SELL signal → sell
                $pnl = ($b['close'] - $buy) * $qty;
                $trades[] = ['buy' => $buy, 'buyT' => $buyT, 'sell' => $b['close'], 'sellT' => $hm($b['epoch']), 'pnl' => $pnl, 'exit' => 'signal'];
                $dayPnl += $pnl;
                $holding = false;
            }
            if ($pos !== 0) {
                $prevPos = $pos;
            }
        }
        if ($holding && $lastClose !== null) {                        // flat at EOD
            $pnl = ($lastClose - $buy) * $qty;
            $trades[] = ['buy' => $buy, 'buyT' => $buyT, 'sell' => $lastClose, 'sellT' => $hm($lastEpoch), 'pnl' => $pnl, 'exit' => 'EOD'];
            $dayPnl += $pnl;
        }

        return [$trades, $dayPnl];
    }

    private function ema(array $v, int $period): array
    {
        $k = 2 / ($period + 1);
        $out = [];
        $prev = null;
        foreach ($v as $i => $x) {
            $prev = $prev === null ? $x : $x * $k + $prev * (1 - $k);
            $out[$i] = $prev;
        }
        return $out;
    }

    private function rs(float $v): string
    {
        return ($v >= 0 ? '+' : '−').'₹'.number_format(abs($v), 0);
    }
}
