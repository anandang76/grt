<?php

namespace App\Http\Controllers;

use App\Services\PaperService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Paper trading — long CE/PE only. Manual UI endpoints; shared logic lives in PaperService
 * (also used by the headless auto-trader). Prices are client-supplied (the live ask/bid).
 */
class PaperController extends Controller
{
    public function __construct(private PaperService $paper) {}

    public function index(Request $r): array
    {
        return ['positions' => $this->paper->listForUser($r->user()->id)];
    }

    public function show(Request $r, int $id): array
    {
        $p = DB::table('paper_positions')->where('user_id', $r->user()->id)->where('id', $id)->firstOrFail();
        return ['position' => $this->paper->shape($p)];
    }

    public function store(Request $r): array
    {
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
            'underlying_price' => 'nullable|numeric',
            'entry_reason' => 'nullable|string|max:60',
        ]);

        $meta = ['entry_reason' => $data['entry_reason'] ?? 'Manual buy', 'entry_underlying' => $data['underlying_price'] ?? null];
        return ['position' => $this->paper->addFill($r->user()->id, $data, $data['stage'], (float) $data['price'], 'manual', $meta)];
    }

    /** Rebuy: open a NEW separate position for this contract (never averages an existing one). */
    public function rebuy(Request $r): array
    {
        $data = $r->validate([
            'security_id' => 'required|string|max:20',
            'segment' => 'required|string|max:12',
            'underlying' => 'required|string|max:30',
            'strike' => 'required|numeric',
            'option_type' => 'required|in:CE,PE',
            'expiry' => 'nullable|date',
            'dhan_symbol' => 'nullable|string|max:80',
            'lot_size' => 'required|integer|min:1|max:100000',
            'price' => 'required|numeric|min:0.01|max:1000000',
            'underlying_price' => 'nullable|numeric',
        ]);
        $meta = ['entry_reason' => 'Rebuy', 'entry_underlying' => $data['underlying_price'] ?? null];
        return ['position' => $this->paper->openFresh($r->user()->id, $data, (float) $data['price'], 'manual', $meta)];
    }

    public function squareOff(Request $r, int $id): array
    {
        $data = $r->validate(['price' => 'required|numeric|min:0|max:1000000', 'underlying_price' => 'nullable|numeric']);
        $meta = ['exit_reason' => 'Manual square off', 'exit_underlying' => $data['underlying_price'] ?? null];
        return ['position' => $this->paper->squareOff($r->user()->id, $id, (float) $data['price'], $meta)];
    }
}
