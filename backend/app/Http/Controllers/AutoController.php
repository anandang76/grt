<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Services\PaperService;
use App\Support\CandleTable;
use App\Support\Nifty50;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Endpoints for the headless auto-trader (Node tick service), authenticated by TICKER_SECRET.
 * The engine computes signals from live ticks (seeded here), reads option chains here, and places
 * paper trades here for a designated user (first super admin). All paper, no real orders.
 */
class AutoController extends Controller
{
    public function __construct(private PaperService $paper) {}

    private function guard(Request $r): void
    {
        if (! hash_equals((string) config('services.ticker.secret'), (string) $r->header('X-Ticker-Secret'))) {
            abort(403);
        }
    }

    private function userId(): int
    {
        return (int) (User::where('role', 'superadmin')->min('id') ?? User::min('id'));
    }

    /** Nearest non-expired expiry's strike ladder for an underlying (CE/PE securityIds + lot). */
    public function chain(Request $r, string $symbol): array
    {
        $this->guard($r);
        $symbol = urldecode($symbol);
        if (! Nifty50::isValid($symbol)) {
            abort(404);
        }

        $rows = DB::table('option_chain')->where('underlying', $symbol)->orderBy('expiry')->orderBy('strike')->get();
        if ($rows->isEmpty()) {
            return ['underlying' => $symbol, 'expiry' => null, 'strikes' => []];
        }
        $today = CarbonImmutable::now('Asia/Kolkata')->format('Y-m-d');
        $expiry = $rows->pluck('expiry')->unique()->sort()->first(fn ($e) => $e >= $today) ?? $rows->min('expiry');

        $byStrike = [];
        foreach ($rows->where('expiry', $expiry) as $o) {
            $k = (string) $o->strike;
            $byStrike[$k]['strike'] = (float) $o->strike;
            $byStrike[$k]['lot'] = $o->lot_size !== null ? (int) $o->lot_size : 1;
            $byStrike[$k][$o->option_type === 'CE' ? 'ce' : 'pe'] = ['securityId' => $o->security_id, 'segment' => $o->segment, 'dhanSymbol' => $o->dhan_symbol];
        }
        $strikes = array_values($byStrike);
        usort($strikes, fn ($a, $b) => $a['strike'] <=> $b['strike']);

        return ['underlying' => $symbol, 'expiry' => $expiry, 'strikes' => $strikes];
    }

    /** Recent 1-minute bars (for UT-Bot warmup), oldest first. */
    public function seed(Request $r, string $symbol): array
    {
        $this->guard($r);
        $symbol = strtoupper(urldecode($symbol));
        if (! CandleTable::exists($symbol)) {
            return ['symbol' => $symbol, 'bars' => []];
        }
        $table = CandleTable::name($symbol);
        $rows = DB::table($table)->orderByDesc('ts')->limit(180)->get()->reverse()->values();
        $bars = $rows->map(fn ($b) => [
            'ts' => CarbonImmutable::parse($b->ts, 'Asia/Kolkata')->timestamp,
            'open' => (float) $b->open, 'high' => (float) $b->high, 'low' => (float) $b->low, 'close' => (float) $b->close,
            'volume' => (int) $b->volume,
        ])->all();

        return ['symbol' => $symbol, 'bars' => $bars];
    }

    /** Open auto positions for the designated user (engine resync + concurrency count). */
    public function positions(Request $r): array
    {
        $this->guard($r);
        $open = collect($this->paper->listForUser($this->userId()))->where('status', 'open')->values()->all();
        return ['positions' => $open, 'open_count' => count($open)];
    }

    /** Engine heartbeat: records that the auto-trader is alive + its current config. */
    public function heartbeat(Request $r): array
    {
        $this->guard($r);
        Setting::put('auto_status', json_encode([
            'at' => now()->toIso8601String(),
            'symbols' => $r->input('symbols', []),
            'max_open' => (int) $r->input('max_open', 0),
            'params' => $r->input('params', []),
        ]), 'auto-trader');
        return ['ok' => true];
    }

    /** Engine status for the UI (no secret): running if a heartbeat arrived in the last 40s. */
    public function status(): array
    {
        $raw = Setting::get('auto_status')?->value;
        $s = $raw ? json_decode($raw, true) : null;
        $at = $s['at'] ?? null;
        $running = $at ? CarbonImmutable::parse($at)->gt(now()->subSeconds(40)) : false;

        return [
            'running' => $running,
            'updated_at' => $at,
            'symbols' => $s['symbols'] ?? [],
            'max_open' => $s['max_open'] ?? 0,
            'params' => $s['params'] ?? [],
            'open_count' => (int) DB::table('paper_positions')->where('user_id', $this->userId())->where('status', 'open')->where('source', 'auto')->count(),
        ];
    }

    /** Place a paper trade: action = open | average | close. */
    public function trade(Request $r): array
    {
        $this->guard($r);
        $action = $r->input('action');
        $uid = $this->userId();

        if ($action === 'close') {
            $data = $r->validate(['id' => 'required|integer', 'price' => 'required|numeric|min:0|max:1000000', 'reason' => 'nullable|string|max:60', 'underlying_price' => 'nullable|numeric']);
            $meta = ['exit_reason' => $data['reason'] ?? 'Auto exit', 'exit_underlying' => $data['underlying_price'] ?? null];
            return ['position' => $this->paper->squareOff($uid, (int) $data['id'], (float) $data['price'], $meta)];
        }

        $data = $r->validate([
            'stage' => 'required|in:buy,avg1,avg2',
            'security_id' => 'required|string|max:20',
            'segment' => 'required|string|max:12',
            'underlying' => 'required|string|max:30',
            'strike' => 'required|numeric',
            'option_type' => 'required|in:CE,PE',
            'expiry' => 'nullable|date',
            'dhan_symbol' => 'nullable|string|max:80',
            'lot_size' => 'required|integer|min:1|max:100000',
            'price' => 'required|numeric|min:0.01|max:1000000',
            'entry_reason' => 'nullable|string|max:60',
            'underlying_price' => 'nullable|numeric',
        ]);
        $meta = ['entry_reason' => $data['entry_reason'] ?? null, 'entry_underlying' => $data['underlying_price'] ?? null];
        return ['position' => $this->paper->addFill($uid, $data, $data['stage'], (float) $data['price'], 'auto', $meta)];
    }
}
