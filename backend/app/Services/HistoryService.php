<?php

namespace App\Services;

use App\Support\CandleTable;
use App\Support\DhanCredentials;
use App\Support\Nifty50;
use App\Support\UtBot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds and stores intraday history for a symbol/day: 1-minute candles with 1-min UT Bot flags,
 * plus 5-minute UT Bot flags written onto the bucket-start rows (separate columns).
 *
 * Data source today is a deterministic demo generator (no real Dhan credentials / static IP yet).
 * When Dhan is connected, replace fetchOneMinute() with a call to Dhan's intraday history API
 * returning the same bar shape; the storage + UT Bot logic below stays the same.
 */
class HistoryService
{
    /**
     * Refresh the last N trading days (today included, up to the current minute) for one symbol:
     * each day is deleted and re-pulled from Dhan (via updateDay). Days Dhan returns nothing for
     * (holidays) are left untouched. Returns ['days'=>int,'minutes'=>int,'dates'=>string[]].
     */
    public function updateRecent(string $symbol, int $days = 5): array
    {
        $dates = $this->recentTradingDays(max(1, $days));
        $minutes = 0;
        $done = 0;
        foreach ($dates as $date) {
            $res = $this->updateDay($symbol, $date);
            if ($res['minutes'] > 0) {
                $minutes += $res['minutes'];
                $done++;
            }
        }
        return ['days' => $done, 'minutes' => $minutes, 'dates' => $dates];
    }

    /** The last $count weekdays (IST), today included, oldest first. */
    private function recentTradingDays(int $count): array
    {
        $out = [];
        $d = CarbonImmutable::now('Asia/Kolkata');
        for ($guard = 0; count($out) < $count && $guard < 40; $guard++, $d = $d->subDay()) {
            if (! $d->isWeekend()) {
                $out[] = $d->format('Y-m-d');
            }
        }
        return array_reverse($out);
    }

    /**
     * Bulk-pull a date range (one Dhan call) and store each trading day. Returns ['days','minutes'].
     */
    public function pullRange(string $symbol, string $from, string $to): array
    {
        $symbol = strtoupper($symbol);
        if (! Nifty50::isValid($symbol)) {
            throw new \InvalidArgumentException("Unknown symbol: $symbol");
        }
        if (! DhanClient::isMapped($symbol) || ! DhanCredentials::current()['token']) {
            return ['days' => 0, 'minutes' => 0];
        }

        $bars = app(DhanClient::class)->intradayRange($symbol, $from, $to);
        $byDate = [];
        foreach ($bars as $b) {
            $byDate[substr($b['ts'], 0, 10)][] = $b;
        }
        $days = 0;
        $minutes = 0;
        foreach ($byDate as $date => $dayBars) {
            $r = $this->storeDay($symbol, $date, $dayBars);
            if ($r['minutes'] > 0) {
                $days++;
                $minutes += $r['minutes'];
            }
        }
        return ['days' => $days, 'minutes' => $minutes];
    }

    /** Update one trading day for one symbol. Returns ['minutes'=>int,'buckets'=>int]. */
    public function updateDay(string $symbol, string $date): array
    {
        $symbol = strtoupper($symbol);
        if (! Nifty50::isValid($symbol)) {
            throw new \InvalidArgumentException("Unknown symbol: $symbol");
        }

        $oneMin = $this->fetchOneMinute($symbol, $date);
        if (! $oneMin) {
            return ['minutes' => 0, 'buckets' => 0];
        }

        return $this->storeDay($symbol, $date, $oneMin);
    }

    /** Compute UT Bot + 5-min flags for a day's raw 1-min bars and store (replacing that day). */
    public function storeDay(string $symbol, string $date, array $oneMinRaw): array
    {
        $symbol = strtoupper($symbol);
        if (! $oneMinRaw) {
            return ['minutes' => 0, 'buckets' => 0];
        }
        $oneMin = UtBot::compute($oneMinRaw, 1, 10);

        // Resample to 5-minute, compute UT Bot, index flags by bucket-start timestamp.
        $fiveMin = UtBot::compute($this->resample5($oneMin), 1, 10);
        $five = [];
        foreach ($fiveMin as $b) {
            $five[$b['ts']] = $b;
        }

        $now = now();
        $rows = [];
        foreach ($oneMin as $b) {
            $f = $five[$b['ts']] ?? null; // non-null only on 5-min bucket starts
            $rows[] = [
                'trade_date' => $date,
                'ts' => $b['ts'],
                'open' => $b['open'], 'high' => $b['high'], 'low' => $b['low'], 'close' => $b['close'],
                'volume' => $b['volume'],
                'atr_1m' => $b['atr_stop'], 'pos_1m' => $b['position'], 'signal_1m' => $b['signal'],
                'atr_5m' => $f['atr_stop'] ?? null, 'pos_5m' => $f['position'] ?? null, 'signal_5m' => $f['signal'] ?? null,
                'updated_at' => $now,
            ];
        }

        $table = CandleTable::ensure($symbol);
        DB::transaction(function () use ($table, $date, $rows) {
            DB::table($table)->where('trade_date', $date)->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        });

        return ['minutes' => count($oneMin), 'buckets' => count($fiveMin)];
    }

    /** Group 1-min bars into 5-min OHLCV (bucket start = first minute's ts). */
    private function resample5(array $oneMin): array
    {
        $out = [];
        $cur = null;
        foreach ($oneMin as $b) {
            $min = (int) CarbonImmutable::parse($b['ts'])->format('Hi');
            $bucket = intdiv((int) CarbonImmutable::parse($b['ts'])->timestamp / 60, 5); // 5-min bucket index
            if (! $cur || $cur['_bucket'] !== $bucket) {
                if ($cur) {
                    unset($cur['_bucket']);
                    $out[] = $cur;
                }
                $cur = ['_bucket' => $bucket, 'ts' => $b['ts'], 'open' => $b['open'], 'high' => $b['high'], 'low' => $b['low'], 'close' => $b['close'], 'volume' => $b['volume']];
            } else {
                $cur['high'] = max($cur['high'], $b['high']);
                $cur['low'] = min($cur['low'], $b['low']);
                $cur['close'] = $b['close'];
                $cur['volume'] += $b['volume'];
            }
            unset($min);
        }
        if ($cur) {
            unset($cur['_bucket']);
            $out[] = $cur;
        }
        return $out;
    }

    /**
     * 1-minute bars for a trading day. Uses real Dhan data when the symbol is mapped and
     * credentials are set; otherwise falls back to the demo generator.
     *
     * @return array<int,array{ts:string,open:float,high:float,low:float,close:float,volume:int}>
     */
    private function fetchOneMinute(string $symbol, string $date): array
    {
        if (DhanClient::isMapped($symbol) && DhanCredentials::current()['token']) {
            return app(DhanClient::class)->intradayDay($symbol, $date);
        }
        return $this->demoOneMinute($symbol, $date);
    }

    /** Deterministic demo 1-minute bars (09:15–15:30 IST) for symbols without a Dhan mapping. */
    private function demoOneMinute(string $symbol, string $date): array
    {
        $day = CarbonImmutable::parse($date, 'Asia/Kolkata');
        if ($day->isWeekend() || $day->isFuture()) {
            return [];
        }

        $seed = crc32($symbol.$date) & 0x7fffffff;
        $rand = function () use (&$seed) {
            $seed = ($seed * 16807) % 2147483647;
            return ($seed - 1) / 2147483646;
        };

        $base = Nifty50::map()[$symbol]['base'] ?? 500.0;
        $price = $base;
        $start = $day->setTime(9, 15);
        $bars = [];
        for ($i = 0; $i < 375; $i++) {
            // Random walk that mean-reverts toward the base, so the intraday range stays realistic.
            $open = $price;
            $move = ($rand() - 0.5) * $base * 0.0016 + ($base - $open) * 0.0025;
            $close = max(1, $open + $move);
            $high = max($open, $close) + $rand() * $base * 0.0007;
            $low = min($open, $close) - $rand() * $base * 0.0007;
            $bars[] = [
                'ts' => $start->addMinutes($i)->format('Y-m-d H:i:s'),
                'open' => round($open, 2), 'high' => round($high, 2), 'low' => round($low, 2), 'close' => round($close, 2),
                'volume' => (int) (2000 + $rand() * 40000),
            ];
            $price = $close;
        }
        return $bars;
    }
}
