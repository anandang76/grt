<?php

namespace App\Http\Controllers;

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

    /** Place a paper trade: action = open | average | close. */
    public function trade(Request $r): array
    {
        $this->guard($r);
        $action = $r->input('action');
        $uid = $this->userId();

        if ($action === 'close') {
            $data = $r->validate(['id' => 'required|integer', 'price' => 'required|numeric|min:0|max:1000000']);
            return ['position' => $this->paper->squareOff($uid, (int) $data['id'], (float) $data['price'])];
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
        ]);
        return ['position' => $this->paper->addFill($uid, $data, $data['stage'], (float) $data['price'], 'auto')];
    }
}
