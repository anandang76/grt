<?php

namespace App\Console\Commands;

use App\Support\CandleTable;
use App\Support\MasterList;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Strategy-model backtest over the master-list scripts. Modes:
 *   flip    — EMA-crossover momentum, always in the market, reverse on every change.
 *   trend   — momentum only when the trend is real (|fast-slow|/price > band); FLAT in chop.
 *   ts      — momentum entry, exit on +target / -stop (₹) or opposite crossover (no flip-churn).
 *   meanrev — RSI fade: buy oversold (<os), short overbought (>ob); exit back to RSI 50 or +/-stop.
 * One lot; P&L = move × lot. Price series = --contract (futdec/…) or the underlying (default).
 *
 *   php artisan grt:backtest-momentum --mode=trend --days=30 --tf=15
 */
class BacktestMomentum extends Command
{
    protected $signature = 'grt:backtest-momentum {--mode=flip} {--days=30} {--tf=15} {--fast=9} {--slow=21}
        {--contract= : futdec|futjan|"" (underlying)} {--charge=150}
        {--band=0.0015} {--target=6000} {--stop=3000} {--rsi=14} {--os=30} {--ob=70} {--log} {--symbol=}';

    protected $description = 'Backtest momentum/trend/target-stop/mean-reversion models over the master list';

    private array $o = [];

    public function handle(): int
    {
        $mode = (string) $this->option('mode');
        foreach (['days', 'tf', 'fast', 'slow', 'charge', 'target', 'stop', 'rsi', 'os', 'ob'] as $k) {
            $this->o[$k] = (int) $this->option($k);
        }
        $this->o['band'] = (float) $this->option('band');
        $this->o['slow'] = max($this->o['fast'] + 1, $this->o['slow']);
        $contract = (string) $this->option('contract');
        $symbols = $this->option('symbol') ? [strtoupper($this->option('symbol'))] : MasterList::symbols();
        if (! $symbols) {
            $this->error('Master list empty.');
            return self::FAILURE;
        }

        $desc = match ($mode) {
            'trend' => sprintf('%dm EMA %d/%d + trend band %.2f%% (flat in chop)', $this->o['tf'], $this->o['fast'], $this->o['slow'], $this->o['band'] * 100),
            'ts' => sprintf('%dm EMA %d/%d entry · +₹%d / -₹%d exit', $this->o['tf'], $this->o['fast'], $this->o['slow'], $this->o['target'], $this->o['stop']),
            'meanrev' => sprintf('%dm RSI%d fade <%d / >%d · exit RSI50 or -₹%d', $this->o['tf'], $this->o['rsi'], $this->o['os'], $this->o['ob'], $this->o['stop']),
            default => sprintf('%dm EMA %d/%d flip (always in market)', $this->o['tf'], $this->o['fast'], $this->o['slow']),
        };
        $this->info(sprintf('MODE=%s · %s · last %d days · %s · ₹%d/trade', strtoupper($mode), $contract ?: 'underlying', $this->o['days'], $desc, $this->o['charge']));
        $this->line(str_repeat('─', 74));
        $this->line(sprintf('%-12s %6s %5s %14s %14s', 'SYMBOL', 'TRADES', 'WIN%', 'GROSS', 'NET'));

        $tot = ['t' => 0, 'g' => 0.0, 'n' => 0.0];
        foreach ($symbols as $sym) {
            $table = CandleTable::name($sym).$contract;
            if (! Schema::hasTable($table)) {
                $this->line(sprintf('%-12s   (no data)', $sym));
                continue;
            }
            $lot = (int) (DB::table('option_chain')->where('underlying', $sym)->value('lot_size') ?? 1);
            $bars = $this->bars($table, $this->o['days'], $this->o['tf']);
            if (count($bars) < $this->o['slow'] + 2) {
                $this->line(sprintf('%-12s   (thin data)', $sym));
                continue;
            }
            $r = $this->sim($mode, $bars, $lot);
            $net = $r['pnl'] - $r['trades'] * $this->o['charge'];
            $tot['t'] += $r['trades'];
            $tot['g'] += $r['pnl'];
            $tot['n'] += $net;
            $this->line(sprintf('%-12s %6d %4d%% %14s %14s', $sym, $r['trades'], $r['wr'], $this->rs($r['pnl']), $this->rs($net)));
            if ($this->option('log')) {
                foreach ($r['log'] as $l) {
                    $this->line('      '.$l);
                }
            }
        }
        $this->line(str_repeat('─', 74));
        $this->info(sprintf('TOTAL  %d trades · GROSS %s · NET %s', $tot['t'], $this->rs($tot['g']), $this->rs($tot['n'])));

        return self::SUCCESS;
    }

    private function sim(string $mode, array $bars, int $lot): array
    {
        $closes = array_column($bars, 'close');
        $ef = $this->ema($closes, $this->o['fast']);
        $es = $this->ema($closes, $this->o['slow']);
        $rsi = $this->rsi($closes, $this->o['rsi']);
        $n = count($bars);
        $hm = fn ($e) => gmdate('d M H:i', $e + 19800);

        $pnl = 0.0;
        $trades = 0;
        $wins = 0;
        $log = [];
        $dir = 0;
        $entry = 0.0;
        $prevSig = 0;
        $start = max($this->o['slow'], $this->o['rsi'] + 1);

        $close = function ($i, $why) use (&$dir, &$entry, &$pnl, &$trades, &$wins, &$log, $bars, $lot, $hm) {
            $p = ($bars[$i]['close'] - $entry) * $dir * $lot;
            $pnl += $p;
            $trades++;
            if ($p > 0) {
                $wins++;
            }
            $log[] = sprintf('%s  CLOSE %-5s @ %.2f  P&L %s  [%s]', $hm($bars[$i]['epoch']), $dir > 0 ? 'LONG' : 'SHORT', $bars[$i]['close'], $this->rs($p), $why);
            $dir = 0;
        };
        $open = function ($i, $d) use (&$dir, &$entry, &$log, $bars, $hm) {
            $dir = $d;
            $entry = $bars[$i]['close'];
            $log[] = sprintf('%s  %-4s @ %.2f', $hm($bars[$i]['epoch']), $d > 0 ? 'BUY' : 'SELL', $entry);
        };

        for ($i = $start; $i < $n; $i++) {
            $price = $bars[$i]['close'];
            if ($mode === 'meanrev') {
                $r = $rsi[$i];
                if ($r === null) {
                    continue;
                }
                if ($dir === 0) {
                    if ($r < $this->o['os']) {
                        $open($i, 1);
                    } elseif ($r > $this->o['ob']) {
                        $open($i, -1);
                    }
                } else {
                    $p = ($price - $entry) * $dir * $lot;
                    $mean = ($dir > 0 && $r >= 50) || ($dir < 0 && $r <= 50);
                    if ($p >= $this->o['target'] || $p <= -$this->o['stop'] || $mean) {
                        $close($i, $p >= $this->o['target'] ? 'target' : ($p <= -$this->o['stop'] ? 'stop' : 'RSI50'));
                    }
                }
                continue;
            }

            $sig = $ef[$i] > $es[$i] ? 1 : -1;

            if ($mode === 'trend') {
                $sep = ($ef[$i] - $es[$i]) / $price;
                $want = $sep > $this->o['band'] ? 1 : ($sep < -$this->o['band'] ? -1 : 0);
                if ($want !== $dir) {
                    if ($dir !== 0) {
                        $close($i, $want === 0 ? 'trend faded' : 'flip');
                    }
                    if ($want !== 0) {
                        $open($i, $want);
                    }
                }
                continue;
            }

            if ($mode === 'ts') {
                if ($dir !== 0) {
                    $p = ($price - $entry) * $dir * $lot;
                    if ($p >= $this->o['target']) {
                        $close($i, 'target');
                    } elseif ($p <= -$this->o['stop']) {
                        $close($i, 'stop');
                    }
                }
                if ($sig !== $prevSig) {
                    if ($dir !== 0 && $dir !== $sig) {
                        $close($i, 'flip');
                    }
                    if ($dir === 0) {
                        $open($i, $sig);
                    }
                    $prevSig = $sig;
                }
                continue;
            }

            // flip
            if ($sig !== $dir) {
                if ($dir !== 0) {
                    $close($i, 'flip');
                }
                $open($i, $sig);
            }
        }

        if ($dir !== 0) {
            $close($n - 1, 'end');
        }

        return ['trades' => $trades, 'wr' => $trades ? round($wins / $trades * 100) : 0, 'pnl' => $pnl, 'log' => $log];
    }

    private function bars(string $table, int $days, int $tf): array
    {
        $dates = DB::table($table)->distinct()->orderByDesc('trade_date')->limit($days)->pluck('trade_date')->sort()->values();
        if ($dates->isEmpty()) {
            return [];
        }
        $rows = DB::table($table)->whereIn('trade_date', $dates->all())->orderBy('ts')->get();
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
        return $bars;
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

    private function rsi(array $c, int $p): array
    {
        $n = count($c);
        $r = array_fill(0, $n, null);
        $ag = 0.0;
        $al = 0.0;
        for ($i = 1; $i < $n; $i++) {
            $ch = $c[$i] - $c[$i - 1];
            $g = max($ch, 0);
            $l = max(-$ch, 0);
            if ($i <= $p) {
                $ag += $g;
                $al += $l;
                if ($i === $p) {
                    $ag /= $p;
                    $al /= $p;
                    $r[$i] = $al == 0 ? 100 : 100 - 100 / (1 + $ag / $al);
                }
            } else {
                $ag = ($ag * ($p - 1) + $g) / $p;
                $al = ($al * ($p - 1) + $l) / $p;
                $r[$i] = $al == 0 ? 100 : 100 - 100 / (1 + $ag / $al);
            }
        }
        return $r;
    }

    private function rs(float $v): string
    {
        return ($v >= 0 ? '+' : '−').'₹'.number_format(abs($v), 0);
    }
}
