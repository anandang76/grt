<?php

namespace App\Console\Commands;

use App\Support\CandleTable;
use App\Support\UtBot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Paper BACKTEST of the futures strategy on stored history (bar-close simulation; no spread/slippage
 * modelled — futures spreads are tiny). Rules:
 *   - Trade on the 5-minute UT-Bot signal. Signal flip => BUY (long, "current month") or SELL
 *     (short, "next month"); if holding the opposite, reverse.
 *   - Book profit and close at +PROFIT (₹3000).
 *   - Average (add 1 lot) only after -AVG_STEP (₹5000) more against; max 3 averages.
 *   - After 3 averages, a further -AVG_STEP against => close and take the opposite trade.
 * P&L = (exit-entry) × dir × lot × lots. Price series = the underlying (futures track it closely).
 *
 *   php artisan grt:backtest-futures EICHERMOT 10
 */
class BacktestFutures extends Command
{
    protected $signature = 'grt:backtest-futures {symbol=EICHERMOT} {days=10} {--log : print every trade}
        {--profit=3000 : take-profit ₹} {--stop=0 : hard stop ₹ (>0 disables averaging/reverse)}
        {--avgstep=5000 : average every this many ₹ against} {--maxavg=3 : max averages}
        {--tf=5 : signal timeframe in minutes}';

    protected $description = 'Backtest the futures signal strategy over stored history';

    private int $profit;
    private int $stop;
    private int $avgStep;
    private int $maxAvg;

    public function handle(): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $days = (int) $this->argument('days');
        $this->profit = (int) $this->option('profit');
        $this->stop = (int) $this->option('stop');
        $this->avgStep = (int) $this->option('avgstep');
        $this->maxAvg = (int) $this->option('maxavg');
        if (! CandleTable::exists($symbol)) {
            $this->error("No stored candles for $symbol.");
            return self::FAILURE;
        }
        $table = CandleTable::name($symbol);
        $lot = (int) (DB::table('option_chain')->where('underlying', $symbol)->value('lot_size') ?? 1);

        $dates = DB::table($table)->distinct()->orderByDesc('trade_date')->limit($days)->pluck('trade_date')
            ->sort()->values();
        if ($dates->isEmpty()) {
            $this->error('No dates.');
            return self::FAILURE;
        }

        $mode = $this->stop > 0 ? sprintf('hard stop -₹%d (no averaging)', $this->stop) : sprintf('avg every -₹%d (max %d) then reverse', $this->avgStep, $this->maxAvg);
        $this->info(sprintf('Backtest %s · %d day(s) %s..%s · lot=%d · +₹%d target · %s',
            $symbol, $dates->count(), $dates->first(), $dates->last(), $lot, $this->profit, $mode));
        $this->line(str_repeat('─', 92));

        $grand = ['pnl' => 0, 'trades' => 0, 'wins' => 0];
        foreach ($dates as $date) {
            $res = $this->runDay($table, $date, $lot);
            $grand['pnl'] += $res['pnl'];
            $grand['trades'] += $res['trades'];
            $grand['wins'] += $res['wins'];
            $this->line(sprintf('%s   trades %2d   win %2d   P&L %s', $date, $res['trades'], $res['wins'], $this->rs($res['pnl'])));
            if ($this->option('log')) {
                foreach ($res['log'] as $l) {
                    $this->line('      '.$l);
                }
            }
        }

        $this->line(str_repeat('─', 92));
        $wr = $grand['trades'] ? round($grand['wins'] / $grand['trades'] * 100) : 0;
        $this->info(sprintf('TOTAL  %d trades · win %d%% · NET P&L %s  (gross, before charges)', $grand['trades'], $wr, $this->rs($grand['pnl'])));
        $charges = $grand['trades'] * 150;
        $this->info(sprintf('After ₹150/trade charges (%d × 150 = ₹%s): %s', $grand['trades'], number_format($charges), $this->rs($grand['pnl'] - $charges)));

        return self::SUCCESS;
    }

    /** Simulate one day, return ['pnl','trades','wins','log']. */
    private function runDay(string $table, string $date, int $lot): array
    {
        $rows = DB::table($table)->where('trade_date', $date)->orderBy('ts')->get();
        $oneMin = $rows->map(fn ($r) => [
            'ts' => $r->ts, 'open' => (float) $r->open, 'high' => (float) $r->high, 'low' => (float) $r->low, 'close' => (float) $r->close, 'volume' => (int) $r->volume,
        ])->all();
        $five = UtBot::compute($this->resampleTf($oneMin, (int) $this->option("tf")), 1, 10);

        $pos = null;         // ['dir'=>1|-1,'avg'=>float,'lots'=>int,'avgs'=>int]
        $prevSig = 0;
        $realized = 0;
        $trades = 0;
        $wins = 0;
        $log = [];

        $open = function ($dir, $price, $t) use (&$pos, &$log) {
            $pos = ['dir' => $dir, 'avg' => $price, 'lots' => 1, 'avgs' => 0];
            $log[] = sprintf('%s  %-4s %s @ %.2f (%s month)', $this->hm($t), $dir > 0 ? 'BUY' : 'SELL', $dir > 0 ? 'LONG' : 'SHORT', $price, $dir > 0 ? 'current' : 'next');
        };
        $close = function ($price, $t, $why) use (&$pos, &$realized, &$trades, &$wins, &$log, $lot) {
            $pnl = ($price - $pos['avg']) * $pos['dir'] * $lot * $pos['lots'];
            $realized += $pnl;
            $trades++;
            if ($pnl > 0) {
                $wins++;
            }
            $log[] = sprintf('%s  CLOSE %s @ %.2f  %dlot  P&L %s  [%s]', $this->hm($t), $pos['dir'] > 0 ? 'LONG' : 'SHORT', $price, $pos['lots'], $this->rs($pnl), $why);
            $pos = null;
            return $pnl;
        };

        foreach ($five as $b) {
            $price = $b['close'];
            $t = $b['ts'];
            $sig = $b['position']; // +1 / -1

            if ($pos) {
                $pnl = ($price - $pos['avg']) * $pos['dir'] * $lot * $pos['lots'];
                if ($pnl >= $this->profit) {
                    $close($price, $t, 'profit +'.$this->profit);
                } elseif ($this->stop > 0) {
                    if ($pnl <= -$this->stop) {
                        $close($price, $t, 'stop -'.$this->stop);
                    }
                } elseif ($pos['avgs'] < $this->maxAvg && $pnl <= -$this->avgStep * ($pos['avgs'] + 1)) {
                    // Average down: add 1 lot at the current price.
                    $pos['avg'] = ($pos['avg'] * $pos['lots'] + $price) / ($pos['lots'] + 1);
                    $pos['lots']++;
                    $pos['avgs']++;
                    $log[] = sprintf('%s  AVG%d  add 1 lot @ %.2f -> avg %.2f (%dlot)', $this->hm($t), $pos['avgs'], $price, $pos['avg'], $pos['lots']);
                } elseif ($pos['avgs'] >= $this->maxAvg && $pnl <= -$this->avgStep * ($this->maxAvg + 1)) {
                    // Exhausted averages and still losing -> reverse.
                    $dir = -$pos['dir'];
                    $close($price, $t, 'reverse');
                    $open($dir, $price, $t);
                }
            }

            // Signal flip: enter / reverse into the new direction.
            if ($sig !== 0 && $sig !== $prevSig) {
                if (! $pos) {
                    $open($sig, $price, $t);
                } elseif ($pos['dir'] !== $sig) {
                    $close($price, $t, 'signal flip');
                    $open($sig, $price, $t);
                }
            }
            if ($sig !== 0) {
                $prevSig = $sig;
            }
        }

        // Close any open position at the last bar (end of day — intraday, flat out).
        if ($pos && ! empty($five)) {
            $last = end($five);
            $close($last['close'], $last['ts'], 'EOD flat');
        }

        return ['pnl' => $realized, 'trades' => $trades, 'wins' => $wins, 'log' => $log];
    }

    private function resampleTf(array $oneMin, int $tf): array
    {
        $sec = max(60, $tf * 60);
        $out = [];
        $cur = null;
        foreach ($oneMin as $b) {
            $bucket = intdiv(CarbonImmutable::parse($b["ts"])->timestamp, $sec);
            if (! $cur || $cur['_b'] !== $bucket) {
                if ($cur) {
                    unset($cur['_b']);
                    $out[] = $cur;
                }
                $cur = ['_b' => $bucket, 'ts' => $b['ts'], 'open' => $b['open'], 'high' => $b['high'], 'low' => $b['low'], 'close' => $b['close'], 'volume' => $b['volume']];
            } else {
                $cur['high'] = max($cur['high'], $b['high']);
                $cur['low'] = min($cur['low'], $b['low']);
                $cur['close'] = $b['close'];
                $cur['volume'] += $b['volume'];
            }
        }
        if ($cur) {
            unset($cur['_b']);
            $out[] = $cur;
        }
        return $out;
    }

    private function hm(string $ts): string
    {
        return CarbonImmutable::parse($ts)->format('H:i');
    }

    private function rs(float $v): string
    {
        return ($v >= 0 ? '+' : '−').'₹'.number_format(abs($v), 0);
    }
}
