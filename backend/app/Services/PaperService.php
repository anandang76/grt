<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Paper-trade position management, shared by the manual UI (PaperController) and the headless
 * auto-trader (AutoController). Long CE/PE only; prices are the fills the caller observed.
 */
class PaperService
{
    public const STAGES = ['buy', 'avg1', 'avg2'];

    /** Open (on Buy) or add a fill (Avg1/Avg2) to the open position for this contract.
     *  $meta may carry entry_reason + entry_underlying (recorded only when the position is opened). */
    public function addFill(int $userId, array $leg, string $stage, float $price, string $source = 'manual', array $meta = []): array
    {
        $qty = (int) $leg['lot_size'];
        $fill = ['stage' => $stage, 'price' => round($price, 2), 'qty' => $qty, 'at' => now()->toIso8601String()];

        $pos = DB::table('paper_positions')
            ->where('user_id', $userId)->where('security_id', $leg['security_id'])->where('status', 'open')->first();

        if (! $pos) {
            $id = DB::table('paper_positions')->insertGetId([
                'user_id' => $userId,
                'underlying' => $leg['underlying'],
                'strike' => $leg['strike'],
                'option_type' => $leg['option_type'],
                'expiry' => $leg['expiry'] ?? null,
                'security_id' => $leg['security_id'],
                'segment' => $leg['segment'],
                'dhan_symbol' => $leg['dhan_symbol'] ?? null,
                'lot_size' => $qty,
                'qty' => $qty,
                'avg_price' => $fill['price'],
                'fills' => json_encode([$fill]),
                'status' => 'open',
                'source' => $source,
                'entry_reason' => $meta['entry_reason'] ?? null,
                'entry_underlying' => $meta['entry_underlying'] ?? null,
                'opened_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $fills = json_decode($pos->fills ?? '[]', true) ?: [];
            if (collect($fills)->contains(fn ($f) => ($f['stage'] ?? null) === $stage)) {
                abort(422, ucfirst($stage).' already done for this position.');
            }
            $fills[] = $fill;
            $newQty = $pos->qty + $qty;
            $avg = round(collect($fills)->sum(fn ($f) => $f['price'] * $f['qty']) / max(1, $newQty), 2);
            DB::table('paper_positions')->where('id', $pos->id)->update([
                'qty' => $newQty, 'avg_price' => $avg, 'fills' => json_encode($fills), 'updated_at' => now(),
            ]);
            $id = $pos->id;
        }

        AuditLog::record('paper_'.$stage, $userId, ['symbol' => $leg['dhan_symbol'] ?? $leg['security_id'], 'price' => $fill['price'], 'source' => $source]);
        return $this->shape(DB::table('paper_positions')->where('id', $id)->first());
    }

    /** Open a brand-new position for this contract (a fresh Buy) — never merges into an existing
     *  open position. Used by the "Rebuy" action to add a separate line item. */
    public function openFresh(int $userId, array $leg, float $price, string $source = 'manual', array $meta = []): array
    {
        $qty = (int) $leg['lot_size'];
        $fill = ['stage' => 'buy', 'price' => round($price, 2), 'qty' => $qty, 'at' => now()->toIso8601String()];
        $id = DB::table('paper_positions')->insertGetId([
            'user_id' => $userId,
            'underlying' => $leg['underlying'],
            'strike' => $leg['strike'],
            'option_type' => $leg['option_type'],
            'expiry' => $leg['expiry'] ?? null,
            'security_id' => $leg['security_id'],
            'segment' => $leg['segment'],
            'dhan_symbol' => $leg['dhan_symbol'] ?? null,
            'lot_size' => $qty,
            'qty' => $qty,
            'avg_price' => $fill['price'],
            'fills' => json_encode([$fill]),
            'status' => 'open',
            'source' => $source,
            'entry_reason' => $meta['entry_reason'] ?? 'Rebuy',
            'entry_underlying' => $meta['entry_underlying'] ?? null,
            'opened_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        AuditLog::record('paper_rebuy', $userId, ['symbol' => $leg['dhan_symbol'] ?? $leg['security_id'], 'price' => $fill['price'], 'source' => $source]);
        return $this->shape(DB::table('paper_positions')->where('id', $id)->first());
    }

    /** Square off an open position at the given (bid) price, recording why + the base price. */
    public function squareOff(int $userId, int $id, float $price, array $meta = []): array
    {
        $p = DB::table('paper_positions')->where('user_id', $userId)->where('id', $id)->where('status', 'open')->firstOrFail();
        $exit = round($price, 2);
        $pnl = round(($exit - (float) $p->avg_price) * $p->qty, 2);
        DB::table('paper_positions')->where('id', $id)->update([
            'status' => 'closed', 'exit_price' => $exit, 'realized_pnl' => $pnl,
            'exit_reason' => $meta['exit_reason'] ?? null, 'exit_underlying' => $meta['exit_underlying'] ?? null,
            'closed_at' => now(), 'updated_at' => now(),
        ]);
        AuditLog::record('paper_squareoff', $userId, ['symbol' => $p->dhan_symbol ?? $p->security_id, 'pnl' => $pnl]);
        return $this->shape(DB::table('paper_positions')->where('id', $id)->first());
    }

    /** @return array<int,array> */
    public function listForUser(int $userId): array
    {
        return DB::table('paper_positions')->where('user_id', $userId)
            ->orderByRaw("status = 'open' desc")->orderByDesc('opened_at')->orderByDesc('id')
            ->get()->map(fn ($p) => $this->shape($p))->all();
    }

    public function shape($p): array
    {
        $fills = json_decode($p->fills ?? '[]', true) ?: [];
        return [
            'id' => $p->id,
            'underlying' => $p->underlying,
            'strike' => (float) $p->strike,
            'option_type' => $p->option_type,
            'expiry' => $p->expiry,
            'security_id' => $p->security_id,
            'segment' => $p->segment,
            'dhan_symbol' => $p->dhan_symbol,
            'lot_size' => (int) $p->lot_size,
            'qty' => (int) $p->qty,
            'avg_price' => (float) $p->avg_price,
            'bought_value' => round((float) $p->avg_price * (int) $p->qty, 2),
            'fills' => $fills,
            'stages_done' => array_column($fills, 'stage'),
            'status' => $p->status,
            'source' => $p->source ?? 'manual',
            'entry_reason' => $p->entry_reason ?? null,
            'entry_underlying' => $p->entry_underlying !== null ? (float) $p->entry_underlying : null,
            'exit_reason' => $p->exit_reason ?? null,
            'exit_underlying' => $p->exit_underlying !== null ? (float) $p->exit_underlying : null,
            'exit_price' => $p->exit_price !== null ? (float) $p->exit_price : null,
            'realized_pnl' => $p->realized_pnl !== null ? (float) $p->realized_pnl : null,
            'opened_at' => $p->opened_at,
            'closed_at' => $p->closed_at,
        ];
    }
}
