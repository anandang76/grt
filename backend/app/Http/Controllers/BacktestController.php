<?php

namespace App\Http\Controllers;

use App\Services\FuturesBacktest;
use App\Support\Nifty50;
use Illuminate\Http\Request;

class BacktestController extends Controller
{
    public function __construct(private FuturesBacktest $bt) {}

    /** Run one day of the futures backtest; the page passes carry state back for the next day. */
    public function run(Request $r): array
    {
        $data = $r->validate([
            'symbol' => 'required|string|max:30',
            'date' => 'required|date',
            'eod' => 'required|in:close,carry',
            'carry' => 'nullable|array',
        ]);
        if (! Nifty50::isValid($data['symbol'])) {
            abort(404, 'Unknown symbol.');
        }

        $carry = null;
        if (! empty($data['carry']) && ! empty($data['carry']['position'])) {
            $p = $data['carry']['position'];
            $carry = [
                'prevSig' => (int) ($data['carry']['prevSig'] ?? 0),
                'position' => [
                    'dir' => (int) $p['dir'] > 0 ? 1 : -1,
                    'contract' => in_array($p['contract'] ?? '', ['DEC', 'JAN'], true) ? $p['contract'] : ($p['dir'] > 0 ? 'DEC' : 'JAN'),
                    'avg' => (float) $p['avg'],
                    'lots' => max(1, (int) $p['lots']),
                    'avgs' => max(0, (int) $p['avgs']),
                ],
            ];
        } elseif (! empty($data['carry'])) {
            $carry = ['prevSig' => (int) ($data['carry']['prevSig'] ?? 0), 'position' => null];
        }

        return $this->bt->runDay($data['symbol'], substr($data['date'], 0, 10), $carry, $data['eod']);
    }
}
