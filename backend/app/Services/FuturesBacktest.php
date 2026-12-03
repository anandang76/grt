<?php

namespace App\Services;

use App\Support\CandleTable;
use App\Support\UtBot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Day-by-day futures backtest for the History Checker page. Signal comes from the UNDERLYING
 * (5-min UT Bot); execution is on the futures: a BUY goes LONG the Dec contract, a SELL goes SHORT
 * the Jan contract. Rules: book at +PROFIT, average at -AVG1 (1st) and -AVG2 (2nd), max 2 averages.
 * Positions can be carried forward to the next day (the page passes the state back in).
 */
class FuturesBacktest
{
    private int $profit = 3000;
    private int $avg1 = 5000;
    private int $avg2 = 10000;
    private int $maxAvg = 2;

    /**
     * @param  array|null  $carry  ['position'=>..,'prevSig'=>int] from a previous (carried) day
     * @return array{date:string,symbol:string,lot:int,realized:float,trades:array,open:?array,prevSig:int,warning:?string}
     */
    public function runDay(string $symbol, string $date, ?array $carry, string $eod): array
    {
        $symbol = strtoupper($symbol);
        $lot = (int) (DB::table('option_chain')->where('underlying', $symbol)->value('lot_size') ?? 1);

        $uTable = CandleTable::name($symbol);
        $decTable = CandleTable::name("$symbol FUT dec");
        $janTable = CandleTable::name("$symbol FUT jan");
        if (! Schema::hasTable($uTable) || ! Schema::hasTable($decTable) || ! Schema::hasTable($janTable)) {
            return ['date' => $date, 'symbol' => $symbol, 'lot' => $lot, 'realized' => 0, 'trades' => [], 'open' => $carry['position'] ?? null, 'prevSig' => $carry['prevSig'] ?? 0, 'warning' => 'Missing underlying/Dec/Jan futures data — run grt:pull-history & grt:pull-futures.'];
    }

        // Underlying 5-min with signal, warmed up with a few prior days.
        $warmFrom = CarbonImmutable::parse($date)->subDays(5)->format('Y-m-d');
        $uBars = UtBot::compute($this->load5m($uTable, $warmFrom, $date), 1, 10);
        $dec = $this->priceMap($decTable, $date);
        $jan = $this->priceMap($janTable, $date);
        if (! $dec && ! $jan) {
            return ['date' => $date, 'symbol' => $symbol, 'lot' => $lot, 'realized' => 0, 'trades' => [], 'open' => $carry['position'] ?? null, 'prevSig' => $carry['prevSig'] ?? 0, 'warning' => "No futures prices for $date."];
        }

        $pos = $carry['position'] ?? null;      // ['dir','contract','avg','lots','avgs']
        $prevSig = (int) ($carry['prevSig'] ?? 0);
        $realized = 0.0;
        $trades = [];
        $decLast = null;
        $janLast = null;
        $lastTs = null;

        $pnlOf = function ($p, $mark) use ($lot) {
            return $p['dir'] > 0 ? ($mark - $p['avg']) * $lot * $p['lots'] : ($p['avg'] - $mark) * $lot * $p['lots'];
        };
        $hm = fn ($epoch) => gmdate('H:i', $epoch + 19800); // epoch -> IST wall clock

        foreach ($uBars as $b) {
            $ts = $b['epoch'];
            $sig = (int) $b['position'];
            if ($b['date'] !== $date) {                 // warmup bars — only track the signal
                if ($sig !== 0) {
                    $prevSig = $sig;
                }
                continue;
            }
            $lastTs = $ts;
            if (isset($dec[$ts])) {
                $decLast = $dec[$ts];
            }
            if (isset($jan[$ts])) {
                $janLast = $jan[$ts];
            }
            $decPrice = $dec[$ts] ?? $decLast;
            $janPrice = $jan[$ts] ?? $janLast;

            // Manage the open position.
            if ($pos) {
                $mark = $pos['dir'] > 0 ? $decPrice : $janPrice;
                if ($mark !== null) {
                    $pnl = $pnlOf($pos, $mark);
                    if ($pnl >= $this->profit) {
                        $realized += $this->closeTrade($pos, $mark, $ts, 'profit +'.$this->profit, $trades, $lot, $hm);
                        $pos = null;
                    } elseif ($pos['avgs'] < $this->maxAvg) {
                        $thr = $pos['avgs'] === 0 ? $this->avg1 : $this->avg2;
                        if ($pnl <= -$thr) {
                            $pos['avg'] = ($pos['avg'] * $pos['lots'] + $mark) / ($pos['lots'] + 1);
                            $pos['lots']++;
                            $pos['avgs']++;
                            $trades[] = ['time' => $hm($ts), 'action' => 'AVG'.$pos['avgs'], 'contract' => $pos['contract'], 'price' => round($mark, 2), 'lots' => $pos['lots'], 'pnl' => null, 'reason' => 'avg at -'.$thr];
                        }
                    }
                }
            }

            // Signal flip -> enter / reverse.
            if ($sig !== 0 && $sig !== $prevSig) {
                if ($pos && $pos['dir'] !== $sig) {
                    $mark = $pos['dir'] > 0 ? $decPrice : $janPrice;
                    if ($mark !== null) {
                        $realized += $this->closeTrade($pos, $mark, $ts, 'signal flip', $trades, $lot, $hm);
                        $pos = null;
                    }
                }
                if (! $pos) {
                    $price = $sig > 0 ? $decPrice : $janPrice;
                    if ($price !== null) {
                        $pos = ['dir' => $sig, 'contract' => $sig > 0 ? 'DEC' : 'JAN', 'avg' => round($price, 2), 'lots' => 1, 'avgs' => 0];
                        $trades[] = ['time' => $hm($ts), 'action' => $sig > 0 ? 'BUY' : 'SELL', 'contract' => $pos['contract'], 'price' => round($price, 2), 'lots' => 1, 'pnl' => null, 'reason' => $sig > 0 ? 'Buy DEC fut' : 'Sell JAN fut'];
                    }
                }
                $prevSig = $sig;
            } elseif ($sig !== 0) {
                $prevSig = $sig;
            }
        }

        // End of day.
        if ($pos && $eod === 'close') {
            $mark = $pos['dir'] > 0 ? $decLast : $janLast;
            if ($mark !== null) {
                $realized += $this->closeTrade($pos, $mark, $lastTs, 'EOD close', $trades, $lot, $hm);
                $pos = null;
            }
        }

        $open = null;
        if ($pos) {
            $mark = $pos['dir'] > 0 ? $decLast : $janLast;
            $open = $pos + ['mark' => $mark !== null ? round($mark, 2) : null, 'pnl' => $mark !== null ? round($pnlOf($pos, $mark), 0) : null];
        }

        return ['date' => $date, 'symbol' => $symbol, 'lot' => $lot, 'realized' => round($realized, 0), 'trades' => $trades, 'open' => $open, 'prevSig' => $prevSig, 'warning' => null];
    }

    private function closeTrade(array $pos, float $mark, int $ts, string $why, array &$trades, int $lot, callable $hm): float
    {
        $pnl = $pos['dir'] > 0 ? ($mark - $pos['avg']) * $lot * $pos['lots'] : ($pos['avg'] - $mark) * $lot * $pos['lots'];
        $trades[] = ['time' => $hm($ts), 'action' => 'CLOSE', 'contract' => $pos['contract'], 'price' => round($mark, 2), 'lots' => $pos['lots'], 'pnl' => round($pnl, 0), 'reason' => $why];
        return $pnl;
    }

    /** 5-min bars with an epoch + date, for the underlying (UT Bot is applied by the caller). */
    private function load5m(string $table, string $from, string $to): array
    {
        $rows = DB::table($table)->where('trade_date', '>=', $from)->where('trade_date', '<=', $to)->orderBy('ts')->get();
        $out = [];
        $cur = null;
        foreach ($rows as $r) {
            $epoch = CarbonImmutable::parse($r->ts, 'Asia/Kolkata')->timestamp;
            $bucket = intdiv($epoch, 300) * 300;
            if (! $cur || $cur['epoch'] !== $bucket) {
                if ($cur) {
                    $out[] = $cur;
                }
                $cur = ['epoch' => $bucket, 'date' => substr($r->ts, 0, 10), 'open' => (float) $r->open, 'high' => (float) $r->high, 'low' => (float) $r->low, 'close' => (float) $r->close, 'volume' => (int) $r->volume];
            } else {
                $cur['high'] = max($cur['high'], (float) $r->high);
                $cur['low'] = min($cur['low'], (float) $r->low);
                $cur['close'] = (float) $r->close;
            }
        }
        if ($cur) {
            $out[] = $cur;
        }
        return $out;
    }

    /** epoch(5-min bucket) => close, for a futures table on one date. */
    private function priceMap(string $table, string $date): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }
        $map = [];
        foreach ($this->load5m($table, $date, $date) as $b) {
            $map[$b['epoch']] = $b['close'];
        }
        return $map;
    }
}
