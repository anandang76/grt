<?php

namespace App\Console\Commands;

use App\Support\CandleTable;
use App\Support\UtBot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ₹2 scalp + ₹10 averaging model. Signal = UT Bot (BUY => long, SELL => short). Book at +target ₹
 * per share (intrabar touch). Average 1 lot every -avgstep ₹ against (max maxavg). Flip on the
 * opposite signal; re-enter in the signal direction when flat. Continuous (held across days).
 * P&L = move × lot. Prices = --contract (futdec/…) or the underlying.
 *
 *   php artisan grt:backtest-scalp TMPV --days=30 --target=2 --avgstep=10 --maxavg=3 --log
 */
class BacktestScalp extends Command
{
    protected $signature = 'grt:backtest-scalp {symbol=TMPV} {--days=30} {--tf=5}
        {--target=2} {--avgstep=10} {--maxavg=3} {--contract=} {--charge=150} {--log}';

    protected $description = '₹2-scalp / ₹10-average futures model backtest for one script';

    public function handle(): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $days = (int) $this->option('days');
        $tf = max(1, (int) $this->option('tf'));
        $target = (float) $this->option('target');
        $step = (float) $this->option('avgstep');
        $maxAvg = (int) $this->option('maxavg');
        $contract = (string) $this->option('contract');
        $charge = (int) $this->option('charge');
        $table = CandleTable::name($symbol).$contract;
        if (! Schema::hasTable($table)) {
            $this->error("No data for $symbol ($table).");
            return self::FAILURE;
        }
        $lot = (int) (DB::table('option_chain')->where('underlying', $symbol)->value('lot_size') ?? 1);

        $dates = DB::table($table)->distinct()->orderByDesc('trade_date')->limit($days)->pluck('trade_date')->sort()->values();
        $rows = DB::table($table)->whereIn('trade_date', $dates->all())->orderBy('ts')->get();

        // Resample to tf with OHLC (need high/low for intrabar target/average touches).
        $bars = [];
        $cur = null;
        $sec = $tf * 60;
        foreach ($rows as $r) {
            $epoch = CarbonImmutable::parse($r->ts, 'Asia/Kolkata')->timestamp;
            $b = intdiv($epoch, $sec);
            if (! $cur || $cur['b'] !== $b) {
                if ($cur) {
                    $bars[] = $cur;
                }
                $cur = ['b' => $b, 'epoch' => $b * $sec, 'open' => (float) $r->open, 'high' => (float) $r->high, 'low' => (float) $r->low, 'close' => (float) $r->close, 'volume' => (int) $r->volume];
            } else {
                $cur['high'] = max($cur['high'], (float) $r->high);
                $cur['low'] = min($cur['low'], (float) $r->low);
                $cur['close'] = (float) $r->close;
            }
        }
        if ($cur) {
            $bars[] = $cur;
        }
        $bars = UtBot::compute($bars, 1, 10);

        $this->info(sprintf('%s · ₹%.0f scalp / ₹%.0f average (max %d) · %dm UT-Bot signal · 1 lot=%d · %s · %d days (%s..%s)',
            $symbol, $target, $step, $maxAvg, $tf, $lot, $contract ?: 'underlying', $dates->count(), $dates->first(), $dates->last()));
        $this->line(str_repeat('─', 80));

        $dir = 0;
        $avg = 0.0;
        $lots = 0;
        $avgs = 0;
        $pnl = 0.0;
        $trades = 0;
        $wins = 0;
        $maxLots = 0;
        $peakLossRs = 0.0;
        $log = [];
        $hm = fn ($e) => gmdate('d M H:i', $e + 19800);

        foreach ($bars as $bar) {
            if ($bar['position'] === null) {
                continue;
            }
            $pos = $bar['position'];

            if ($dir !== 0) {
                // Average once per bar if price went -step beyond the current avg (intrabar touch).
                if ($avgs < $maxAvg && (($dir > 0 && $bar['low'] <= $avg - $step) || ($dir < 0 && $bar['high'] >= $avg + $step))) {
                    $ap = $dir > 0 ? $avg - $step : $avg + $step;
                    $avg = ($avg * $lots + $ap) / ($lots + 1);
                    $lots++;
                    $avgs++;
                    $maxLots = max($maxLots, $lots);
                    $log[] = sprintf('%s  AVG%d %-5s @ %.2f -> avg %.2f (%d lots)', $hm($bar['epoch']), $avgs, $dir > 0 ? 'LONG' : 'SHORT', $ap, $avg, $lots);
                }
                // Track worst unrealised ₹ (risk peek).
                $adverse = ($dir > 0 ? ($bar['low'] - $avg) : ($avg - $bar['high'])) * $lot * $lots;
                $peakLossRs = min($peakLossRs, $adverse);
                // Target (intrabar touch at avg ± target).
                if (($dir > 0 && $bar['high'] >= $avg + $target) || ($dir < 0 && $bar['low'] <= $avg - $target)) {
                    $p = $target * $lot * $lots;
                    $pnl += $p;
                    $trades++;
                    $wins++;
                    $log[] = sprintf('%s  BOOK %-5s @ %.2f  +₹%s  (%d lots)', $hm($bar['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $dir > 0 ? $avg + $target : $avg - $target, number_format($p, 0), $lots);
                    $dir = 0;
                }
            }

            // Signal: open when flat, flip on opposite signal.
            if ($pos !== 0) {
                if ($dir !== 0 && $dir !== $pos) {
                    $p = ($bar['close'] - $avg) * $dir * $lot * $lots;
                    $pnl += $p;
                    $trades++;
                    if ($p > 0) {
                        $wins++;
                    }
                    $log[] = sprintf('%s  FLIP  close %-5s @ %.2f  P&L %s  (%d lots)', $hm($bar['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $bar['close'], $this->rs($p), $lots);
                    $dir = 0;
                }
                if ($dir === 0) {
                    $dir = $pos;
                    $avg = $bar['close'];
                    $lots = 1;
                    $avgs = 0;
                    $maxLots = max($maxLots, 1);
                    $log[] = sprintf('%s  %-4s @ %.2f', $hm($bar['epoch']), $pos > 0 ? 'BUY' : 'SELL', $avg);
                }
            }
        }
        if ($dir !== 0) {
            $last = end($bars);
            $p = ($last['close'] - $avg) * $dir * $lot * $lots;
            $pnl += $p;
            $trades++;
            if ($p > 0) {
                $wins++;
            }
            $log[] = sprintf('%s  END   close %-5s @ %.2f  P&L %s  (%d lots)', $hm($last['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $last['close'], $this->rs($p), $lots);
        }

        if ($this->option('log')) {
            foreach ($log as $l) {
                $this->line($l);
            }
            $this->line(str_repeat('─', 80));
        }
        $net = $pnl - $trades * $charge;
        $this->info(sprintf('TRADES %d · WIN %d%% · GROSS %s · NET (−₹%d/trade) %s', $trades, $trades ? round($wins / $trades * 100) : 0, $this->rs($pnl), $charge, $this->rs($net)));
        $this->line(sprintf('Max lots held: %d  (margin/exposure peak ≈ %d × %d shares)  ·  worst unrealised dip: %s',
            $maxLots, $maxLots, $lot, $this->rs($peakLossRs)));

        return self::SUCCESS;
    }

    private function rs(float $v): string
    {
        return ($v >= 0 ? '+' : '−').'₹'.number_format(abs($v), 0);
    }
}
