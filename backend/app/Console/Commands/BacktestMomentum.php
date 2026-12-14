<?php

namespace App\Console\Commands;

use App\Support\CandleTable;
use App\Support\MasterList;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Momentum model backtest (separate from the UT-Bot strategy). Momentum = EMA crossover on the
 * futures close: fast EMA > slow EMA => up momentum (go LONG 1 lot); cross down => DOWN (flip to
 * SHORT). Always one lot, reverse on every momentum change (close + open opposite). Continuous
 * across the window (holds until momentum flips). Reports per-symbol and total P&L.
 *
 *   php artisan grt:backtest-momentum --days=10 --tf=5 --fast=9 --slow=21 --contract=futdec
 */
class BacktestMomentum extends Command
{
    protected $signature = 'grt:backtest-momentum {--days=10} {--tf=5} {--fast=9} {--slow=21}
        {--contract=futdec : futdec|futjan|"" (underlying)} {--charge=150} {--log}';

    protected $description = 'Backtest a momentum (EMA-crossover) futures model over the master-list scripts';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $tf = max(1, (int) $this->option('tf'));
        $fast = max(2, (int) $this->option('fast'));
        $slow = max($fast + 1, (int) $this->option('slow'));
        $contract = (string) $this->option('contract');
        $charge = (int) $this->option('charge');
        $symbols = MasterList::symbols();
        if (! $symbols) {
            $this->error('Master list empty.');
            return self::FAILURE;
        }

        $this->info(sprintf('Momentum model · %s · last %d days · %dm EMA %d/%d crossover · 1 lot, flip on momentum change · ₹%d/trade',
            $contract ?: 'underlying', $days, $tf, $fast, $slow, $charge));
        $this->line(str_repeat('─', 86));
        $this->line(sprintf('%-12s %6s %6s %5s %14s %14s', 'SYMBOL', 'DAYS', 'TRADES', 'WIN%', 'GROSS P&L', 'NET P&L'));

        $tot = ['t' => 0, 'g' => 0.0, 'n' => 0.0];
        foreach ($symbols as $sym) {
            $table = CandleTable::name($sym).$contract;
            if (! Schema::hasTable($table)) {
                $this->line(sprintf('%-12s   (no %s data)', $sym, $contract ?: 'underlying'));
                continue;
            }
            $lot = (int) (DB::table('option_chain')->where('underlying', $sym)->value('lot_size') ?? 1);
            $r = $this->runSymbol($table, $days, $tf, $fast, $slow, $lot);
            $net = $r['pnl'] - $r['trades'] * $charge;
            $tot['t'] += $r['trades'];
            $tot['g'] += $r['pnl'];
            $tot['n'] += $net;
            $this->line(sprintf('%-12s %6d %6d %4d%% %14s %14s', $sym, $r['days'], $r['trades'], $r['wr'], $this->rs($r['pnl']), $this->rs($net)));
            if ($this->option('log')) {
                foreach ($r['log'] as $l) {
                    $this->line('      '.$l);
                }
            }
        }

        $this->line(str_repeat('─', 86));
        $this->info(sprintf('TOTAL  %d trades · GROSS %s · NET (after ₹%d/trade) %s', $tot['t'], $this->rs($tot['g']), $charge, $this->rs($tot['n'])));

        return self::SUCCESS;
    }

    private function runSymbol(string $table, int $days, int $tf, int $fast, int $slow, int $lot): array
    {
        $dates = DB::table($table)->distinct()->orderByDesc('trade_date')->limit($days)->pluck('trade_date')->sort()->values();
        if ($dates->isEmpty()) {
            return ['days' => 0, 'trades' => 0, 'wr' => 0, 'pnl' => 0, 'log' => []];
        }
        $rows = DB::table($table)->whereIn('trade_date', $dates->all())->orderBy('ts')->get();

        // Resample to tf-minute closes.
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
                $cur = ['b' => $bucket, 'epoch' => $bucket * $sec, 'close' => (float) $r->close];
            } else {
                $cur['close'] = (float) $r->close;
            }
        }
        if ($cur) {
            $bars[] = $cur;
        }

        $closes = array_column($bars, 'close');
        $ef = $this->ema($closes, $fast);
        $es = $this->ema($closes, $slow);

        $dir = 0;       // +1 long, -1 short
        $entry = 0.0;
        $pnl = 0.0;
        $trades = 0;
        $wins = 0;
        $log = [];
        $hm = fn ($e) => gmdate('d M H:i', $e + 19800);

        for ($i = $slow; $i < count($bars); $i++) {
            $mom = $ef[$i] > $es[$i] ? 1 : -1;
            if ($mom !== $dir) {
                $price = $bars[$i]['close'];
                if ($dir !== 0) {
                    $p = ($price - $entry) * $dir * $lot;
                    $pnl += $p;
                    $trades++;
                    if ($p > 0) {
                        $wins++;
                    }
                    $log[] = sprintf('%s  CLOSE %-5s @ %.2f  P&L %s', $hm($bars[$i]['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $price, $this->rs($p));
                }
                $dir = $mom;
                $entry = $price;
                $log[] = sprintf('%s  %-4s @ %.2f  (momentum %s)', $hm($bars[$i]['epoch']), $dir > 0 ? 'BUY' : 'SELL', $price, $dir > 0 ? 'UP' : 'DOWN');
            }
        }
        // Close the final open position at the last bar.
        if ($dir !== 0 && $bars) {
            $price = end($bars)['close'];
            $p = ($price - $entry) * $dir * $lot;
            $pnl += $p;
            $trades++;
            if ($p > 0) {
                $wins++;
            }
            $log[] = sprintf('%s  CLOSE %-5s @ %.2f  P&L %s  [end]', $hm(end($bars)['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $price, $this->rs($p));
        }

        return ['days' => $dates->count(), 'trades' => $trades, 'wr' => $trades ? round($wins / $trades * 100) : 0, 'pnl' => $pnl, 'log' => $log];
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
