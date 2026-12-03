// Headless auto-trader for LUPIN and M&M (paper only). Runs inside the tick service, sharing its
// Dhan feed. Computes the combined 1m+5m UT-Bot signal from live underlying ticks (seeded from the
// backend), and manages long CE/PE paper positions via the secret-authed /api/auto endpoints:
//
//   Entry   : fresh STRONG BUY -> buy ATM CE at ask; STRONG SELL -> ATM PE at ask (max 4 open).
//   Winners : "chase close" — arm at +armTarget, trail the peak, close on `giveback` pullback or
//             at `hardCap`. Measured on the executable bid.
//   Adverse : underlying -adversePts against, while the 5m still supports the side -> average
//             (Avg1/Avg2, max 3 legs). No automatic stop-loss — the user cuts losers by hand.
import { computeUTBot } from './utbot.js';

// Symbols the engine auto-trades (all paper).
const SYMBOLS = ['EICHERMOT', 'M&M', 'LUPIN', 'TATASTEEL', 'CANBK', 'TMPV'];
const MAX_OPEN = 20;
// Take-profit is driven purely by total ₹ P&L (on the executable bid): arm the chase at RUPEE_ARM,
// let it run as high as possible, and close when it gives back RUPEE_TRAIL from the peak — never
// locking below RUPEE_ARM. No per-unit premium target, no hard cap.
const RUPEE_ARM = 800;
const RUPEE_TRAIL = 300;

const istMinutes = () => {
  const p = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Kolkata', weekday: 'short', hour: '2-digit', minute: '2-digit', hour12: false }).formatToParts(new Date());
  const o = Object.fromEntries(p.map((x) => [x.type, x.value]));
  return { m: +o.hour * 60 + +o.minute, weekend: o.weekday === 'Sat' || o.weekday === 'Sun' };
};
const entryWindowOpen = () => { const t = istMinutes(); return !t.weekend && t.m >= 560 && t.m <= 905; };   // 09:20–15:05
const marketOpen = () => { const t = istMinutes(); return !t.weekend && t.m >= 555 && t.m <= 931; };          // 09:15–15:31
const bestAsk = (d) => (d?.ask || []).find((a) => a.p > 0)?.p ?? (d?.ltp > 0 ? d.ltp : null);
const bestBid = (d) => (d?.bid || []).find((b) => b.p > 0)?.p ?? (d?.ltp > 0 ? d.ltp : null);

function applyTick(bars, tfSec, sec, price) {
  const start = Math.floor(sec / tfSec) * tfSec;
  const last = bars[bars.length - 1];
  if (last && last.ts_epoch === start) { last.high = Math.max(last.high, price); last.low = Math.min(last.low, price); last.close = price; }
  else if (!last || start > last.ts_epoch) { bars.push({ ts_epoch: start, open: price, high: price, low: price, close: price }); if (bars.length > 1500) bars.shift(); }
}
function resample5(bars) {
  const out = []; let cur = null;
  for (const b of bars) { const bucket = Math.floor(b.ts_epoch / 300) * 300;
    if (!cur || cur.ts_epoch !== bucket) { if (cur) out.push(cur); cur = { ts_epoch: bucket, open: b.open, high: b.high, low: b.low, close: b.close }; }
    else { cur.high = Math.max(cur.high, b.high); cur.low = Math.min(cur.low, b.low); cur.close = b.close; } }
  if (cur) out.push(cur);
  return out;
}
const lastPos = (bars) => { const r = computeUTBot(bars, 1, 10); return r.length ? r[r.length - 1].ut_bot_position : 0; };
const nearestStrike = (strikes, spot) => { let best = null, bd = Infinity; for (const s of strikes) { const d = Math.abs(s.strike - spot); if (d < bd) { bd = d; best = s; } } return best; };

export function startStrategy({ feed, backend, secret, log }) {
  const state = {};        // symbol -> { bars, spot, chain, atm, p1, p5, prevCombined, pos, busy }
  const optDepth = new Map(); // securityId -> depth packet
  const optMeta = new Map();  // securityId -> { symbol, type, strike, lot, leg }
  let openCount = 0;

  async function api(path, body) {
    const r = await fetch(backend + path, { method: body ? 'POST' : 'GET', headers: { 'X-Ticker-Secret': secret, Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined });
    if (!r.ok) throw new Error(`${path} ${r.status}`);
    return r.json();
  }

  function signals(sym) {
    const st = state[sym];
    if (st.bars.length < 15) return;
    st.p1 = lastPos(st.bars);
    st.p5 = lastPos(resample5(st.bars));
  }

  function subscribeAtm() {
    for (const sym of SYMBOLS) {
      const st = state[sym];
      if (!st.chain?.strikes?.length || st.spot == null) continue;
      const atm = nearestStrike(st.chain.strikes, st.spot);
      if (!atm) continue;
      st.atm = atm;
      for (const type of ['ce', 'pe']) {
        const leg = atm[type];
        if (!leg) continue;
        optMeta.set(String(leg.securityId), { symbol: sym, type: type === 'ce' ? 'CE' : 'PE', strike: atm.strike, lot: atm.lot, leg });
        feed.ensure(`OPT:${leg.securityId}`, { segment: leg.segment, securityId: leg.securityId, mode: 'full' });
      }
    }
  }

  async function resync() {
    try {
      const r = await api('/api/auto/positions');
      openCount = r.open_count;
      const heldIds = {}; // underlying -> { CE: id, PE: id }
      for (const p of r.positions) {
        const st = state[p.underlying];
        if (!st) continue;
        const t = p.option_type; // CE | PE
        (heldIds[p.underlying] ||= {})[t] = p.id;
        const prev = st.pos[t];
        st.pos[t] = {
          id: p.id, symbol: p.underlying, securityId: p.security_id, type: t, avg: p.avg_price,
          qty: p.qty, legs: p.stages_done.length, strike: p.strike, segment: p.segment, dhanSymbol: p.dhan_symbol, lot: p.lot_size,
          peakGain: prev?.id === p.id ? prev.peakGain : 0, armed: prev?.id === p.id ? prev.armed : false,
          entryUnderlying: prev?.id === p.id ? prev.entryUnderlying : st.spot,
        };
        feed.ensure(`OPT:${p.security_id}`, { segment: p.segment, securityId: p.security_id, mode: 'full' });
      }
      // Clear slots whose position is no longer open (chased, or user squared off).
      for (const sym of SYMBOLS) for (const t of ['CE', 'PE']) {
        const cur = state[sym].pos[t];
        if (cur && heldIds[sym]?.[t] !== cur.id) state[sym].pos[t] = null;
      }
    } catch (e) { log('auto resync:', e.message); }
  }

  // Open ONE auto position per side: 1 CE and/or 1 PE per symbol (never a second of the same side).
  async function tryOpen(sym, type) {
    const st = state[sym];
    if (st.busy || st.pos[type] || openCount >= MAX_OPEN || !st.atm) return;
    const leg = type === 'CE' ? st.atm.ce : st.atm.pe;
    if (!leg) return;
    const ask = bestAsk(optDepth.get(String(leg.securityId)));
    if (ask == null) return; // no price yet
    st.busy = true;
    try {
      const r = await api('/api/auto/trade', { action: 'open', stage: 'buy', security_id: leg.securityId, segment: leg.segment, underlying: sym, strike: st.atm.strike, option_type: type, expiry: st.chain.expiry, dhan_symbol: leg.dhanSymbol, lot_size: st.atm.lot || 1, price: ask, entry_reason: type === 'CE' ? 'STRONG BUY' : 'STRONG SELL', underlying_price: st.spot });
      openCount++;
      st.pos[type] = { id: r.position.id, symbol: sym, securityId: leg.securityId, type, avg: r.position.avg_price, qty: r.position.qty, legs: 1, strike: st.atm.strike, segment: leg.segment, dhanSymbol: leg.dhanSymbol, lot: st.atm.lot || 1, peakGain: 0, armed: false, entryUnderlying: st.spot };
      feed.ensure(`OPT:${leg.securityId}`, { segment: leg.segment, securityId: leg.securityId, mode: 'full' });
      log(`AUTO OPEN ${type} ${leg.dhanSymbol} @ ${ask} (${sym})`);
    } catch (e) { log('auto open:', e.message); } finally { st.busy = false; }
  }

  // Square off a position at the live bid (used by the take-profit chase only).
  async function closeAt(pos, reason) {
    const st = state[pos.symbol];
    if (st.busy || st.pos[pos.type]?.id !== pos.id) return false;
    const bid = bestBid(optDepth.get(String(pos.securityId)));
    if (bid == null) return false;
    st.busy = true;
    try {
      await api('/api/auto/trade', { action: 'close', id: pos.id, price: bid, reason, underlying_price: st.spot });
      openCount = Math.max(0, openCount - 1);
      st.pos[pos.type] = null;
      log(`AUTO CLOSE(${reason}) ${pos.dhanSymbol} @ ${bid} (${((bid - pos.avg) * pos.qty).toFixed(0)}) ${pos.symbol}`);
      return true;
    } catch (e) { log('auto close:', e.message); return false; } finally { st.busy = false; }
  }

  async function manageTp(pos) {
    const st = state[pos.symbol];
    if (st.busy) return;
    const bid = bestBid(optDepth.get(String(pos.securityId)));
    if (bid == null) return;
    const rupee = (bid - pos.avg) * pos.qty;   // total ₹ P&L on the executable bid
    if (rupee >= RUPEE_ARM) pos.armed = true;
    if (!pos.armed) return;
    pos.peakGain = Math.max(pos.peakGain, rupee); // peak ₹ P&L
    const trailStop = Math.max(pos.peakGain - RUPEE_TRAIL, RUPEE_ARM);
    if (rupee < pos.peakGain && rupee <= trailStop) {
      await closeAt(pos, `Chase close ₹${rupee.toFixed(0)} (peak ₹${pos.peakGain.toFixed(0)})`);
    }
  }

  function onTick(tick) {
    const st = state[tick.s];
    if (!st) return;
    st.spot = tick.ltp;
    applyTick(st.bars, 60, Math.floor((tick.ts || Date.now()) / 1000), tick.ltp);
    signals(tick.s);
    if (!marketOpen()) return;
    const combined = st.p1 > 0 && st.p5 > 0 ? 'strong-buy' : st.p1 < 0 && st.p5 < 0 ? 'strong-sell' : 'neutral';
    if (combined !== st.prevCombined) {
      st.prevCombined = combined;
      // On a strong signal (incl. a reversal) open the matching side if not already held — the
      // opposite option is LEFT OPEN (it chases out / is cut manually). One CE + one PE per symbol.
      if (entryWindowOpen()) {
        if (combined === 'strong-buy') tryOpen(tick.s, 'CE');
        else if (combined === 'strong-sell') tryOpen(tick.s, 'PE');
      }
    }
    // No auto-averaging — the positions page prompts the user to average instead.
  }

  function onDepth(d) {
    const m = String(d.s || '').match(/^OPT:(\d+)$/);
    if (!m) return;
    const sid = m[1];
    optDepth.set(sid, d);
    for (const sym of SYMBOLS) {
      const st = state[sym];
      if (!st) continue; // bootstrap may still be populating state
      for (const t of ['CE', 'PE']) {
        const pos = st.pos[t];
        if (pos && String(pos.securityId) === sid) manageTp(pos);
      }
    }
  }

  async function bootstrap() {
    for (const sym of SYMBOLS) {
      state[sym] = { bars: [], spot: null, chain: null, atm: null, p1: 0, p5: 0, prevCombined: 'neutral', pos: { CE: null, PE: null }, busy: false };
      try { const seed = await api(`/api/auto/seed/${encodeURIComponent(sym)}`); state[sym].bars = seed.bars.map((b) => ({ ts_epoch: b.ts, open: b.open, high: b.high, low: b.low, close: b.close })); } catch (e) { log('auto seed', sym, e.message); }
      try { state[sym].chain = await api(`/api/auto/chain/${encodeURIComponent(sym)}`); } catch (e) { log('auto chain', sym, e.message); }
      feed.ensure(sym, { mode: 'ticker' });
      signals(sym);
    }
    await resync();
    subscribeAtm();
    log(`auto-trader ready: ${SYMBOLS.join(', ')} (max ${MAX_OPEN} open)`);
  }

  const heartbeat = () => api('/api/auto/heartbeat', { symbols: SYMBOLS, max_open: MAX_OPEN, params: { RUPEE_ARM, RUPEE_TRAIL } }).catch(() => {});

  bootstrap().then(heartbeat);
  const t1 = setInterval(subscribeAtm, 30_000);   // follow spot to the current ATM strike
  const t2 = setInterval(resync, 20_000);          // pick up manual square-offs + stay consistent
  const t3 = setInterval(heartbeat, 15_000);       // tell the UI we're alive

  return { onTick, onDepth, stop() { clearInterval(t1); clearInterval(t2); clearInterval(t3); } };
}
