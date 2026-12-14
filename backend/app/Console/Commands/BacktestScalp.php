<?php

namespace App\Console\Commands;

use App\Support\CandleTable;
use App\Support\UtBot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ₹target scalp + ₹step averaging model. Signal: utbot (UT-Bot flip) or trend (EMA sep > band).
 * BUY → long, SELL → short. Book at +target ₹/share (intrabar). Average 1 lot each -step ₹ against
 * (up to maxavg averages → maxavg+1 lots max). Flip on opposite signal; hold through a neutral
 * trend; re-enter in the signal direction when flat. Continuous — NO end-of-day exit. P&L = move × lot.
 *
 *   php artisan grt:backtest-scalp TMPV --signal=trend --target=2 --avgstep=10 --maxavg=4 --log
 */
class BacktestScalp extends Command
{
    protected $signature = 'grt:backtest-scalp {symbol=TMPV} {--days=30} {--tf=15} {--signal=trend}
        {--target=2} {--avgstep=10} {--maxavg=4} {--fast=9} {--slow=21} {--band=0.0015}
        {--contract=} {--charge=150} {--log}';

    protected $description = '₹2-scalp / ₹10-average futures model (trend or UT-Bot signal), continuous';

    public function handle(): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $days = (int) $this->option('days');
        $tf = max(1, (int) $this->option('tf'));
        $signal = (string) $this->option('signal');
        $target = (float) $this->option('target');
        $step = (float) $this->option('avgstep');
        $maxAvg = (int) $this->option('maxavg');
        $fast = (int) $this->option('fast');
        $slow = max($fast + 1, (int) $this->option('slow'));
        $band = (float) $this->option('band');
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
                $cur = ['b' => $b, 'epoch' => $b * $sec, 'open' => (float) $r->open, 'high' => (float) $r->high, 'low' => (float) $r->low, 'close' => (float) $r->close];
            } else {
                $cur['high'] = max($cur['high'], (float) $r->high);
                $cur['low'] = min($cur['low'], (float) $r->low);
                $cur['close'] = (float) $r->close;
            }
        }
        if ($cur) {
            $bars[] = $cur;
        }

        $closes = array_column($bars, 'close');
        $ef = $this->ema($closes, $fast);
        $es = $this->ema($closes, $slow);
        if ($signal !== 'trend') {
            $bars = UtBot::compute($bars, 1, 10);
        }

        $sigDesc = $signal === 'trend' ? sprintf('%dm trend (EMA %d/%d band %.2f%%)', $tf, $fast, $slow, $band * 100) : sprintf('%dm UT-Bot', $tf);
        $this->info(sprintf('%s · ₹%.0f scalp / ₹%.0f avg (max %d lots) · %s · lot=%d · %s · carry across days · %d days (%s..%s)',
            $symbol, $target, $step, $maxAvg + 1, $sigDesc, $lot, $contract ?: 'underlying', $dates->count(), $dates->first(), $dates->last()));
        $this->line(str_repeat('─', 84));

        $dir = 0;
        $avg = 0.0;
        $lots = 0;
        $avgs = 0;
        $lastFill = 0.0;
        $pnl = 0.0;
        $trades = 0;
        $wins = 0;
        $maxLots = 0;
        $peakLoss = 0.0;
        $log = [];
        $hm = fn ($e) => gmdate('d M H:i', $e + 19800);

        foreach ($bars as $i => $bar) {
            $desired = $signal === 'trend'
                ? (($ef[$i] - $es[$i]) / $bar['close'] > $band ? 1 : (($ef[$i] - $es[$i]) / $bar['close'] < -$band ? -1 : 0))
                : (int) ($bar['position'] ?? 0);

            if ($dir !== 0) {
                // Average each -step ₹ against, up to maxavg (multiple levels in one bar allowed).
                while ($avgs < $maxAvg && (($dir > 0 && $bar['low'] <= $lastFill - $step) || ($dir < 0 && $bar['high'] >= $lastFill + $step))) {
                    $ap = $dir > 0 ? $lastFill - $step : $lastFill + $step;
                    $avg = ($avg * $lots + $ap) / ($lots + 1);
                    $lots++;
                    $avgs++;
                    $lastFill = $ap;
                    $maxLots = max($maxLots, $lots);
                    $log[] = sprintf('%s  AVG%d %-5s @ %.2f → avg %.2f (%d lots)', $hm($bar['epoch']), $avgs, $dir > 0 ? 'LONG' : 'SHORT', $ap, $avg, $lots);
                }
                $adverse = ($dir > 0 ? $bar['low'] - $avg : $avg - $bar['high']) * $lot * $lots;
                $peakLoss = min($peakLoss, $adverse);
                // Target.
                if (($dir > 0 && $bar['high'] >= $avg + $target) || ($dir < 0 && $bar['low'] <= $avg - $target)) {
                    $p = $target * $lot * $lots;
                    $pnl += $p;
                    $trades++;
                    $wins++;
                    $log[] = sprintf('%s  BOOK %-5s @ %.2f  +₹%s  (%d lots)', $hm($bar['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $dir > 0 ? $avg + $target : $avg - $target, number_format($p, 0), $lots);
                    $dir = 0;
                }
            }

            // Flip on a confirmed opposite trend; hold through neutral.
            if ($dir !== 0 && $desired !== 0 && $desired !== $dir) {
                $p = ($bar['close'] - $avg) * $dir * $lot * $lots;
                $pnl += $p;
                $trades++;
                if ($p > 0) {
                    $wins++;
                }
                $log[] = sprintf('%s  FLIP  close %-5s @ %.2f  P&L %s  (%d lots)', $hm($bar['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $bar['close'], $this->rs($p), $lots);
                $dir = 0;
            }
            // Enter in the signal direction when flat.
            if ($dir === 0 && $desired !== 0) {
                $dir = $desired;
                $avg = $bar['close'];
                $lastFill = $bar['close'];
                $lots = 1;
                $avgs = 0;
                $maxLots = max($maxLots, 1);
                $log[] = sprintf('%s  %-4s @ %.2f', $hm($bar['epoch']), $desired > 0 ? 'BUY' : 'SELL', $avg);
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
            $this->line(str_repeat('─', 84));
        }
        $net = $pnl - $trades * $charge;
        $this->info(sprintf('TRADES %d · WIN %d%% · GROSS %s · NET (−₹%d/trade) %s', $trades, $trades ? round($wins / $trades * 100) : 0, $this->rs($pnl), $charge, $this->rs($net)));
        $this->line(sprintf('Max lots held: %d (peak exposure ≈ %s shares) · worst unrealised dip: %s', $maxLots, number_format($maxLots * $lot), $this->rs($peakLoss)));

        return self::SUCCESS;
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
