import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { Alert } from '../components/ui';
import { runBacktest } from '../lib/backtest';
import { getInstruments } from '../lib/watchlist';

const nf = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 });
const rs = (v) => (v == null ? '—' : `${v >= 0 ? '+' : '−'}₹${nf.format(Math.abs(v))}`);
const cls = (v) => (v == null ? '' : v >= 0 ? 'pos' : 'neg');
const nextWeekday = (d) => { const x = new Date(`${d}T00:00:00`); do { x.setDate(x.getDate() + 1); } while (x.getDay() === 0 || x.getDay() === 6); return x.toISOString().slice(0, 10); };

export default function HistoryChecker() {
  const [symbols, setSymbols] = useState([]);
  const [symbol, setSymbol] = useState('EICHERMOT');
  const [date, setDate] = useState('2026-11-02');
  const [eod, setEod] = useState('close');
  const [carry, setCarry] = useState(null);      // { position, prevSig } carried across days
  const [runs, setRuns] = useState([]);          // most-recent-first day results
  const [cum, setCum] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => { document.title = 'History Checker'; getInstruments().then((r) => setSymbols((r.instruments || []).map((i) => i.symbol))).catch(() => {}); return () => { document.title = 'GR Trading'; }; }, []);

  const reset = () => { setCarry(null); setRuns([]); setCum(0); setError(''); };

  const run = async () => {
    if (busy) return;
    setBusy(true); setError('');
    try {
      const r = await runBacktest({ symbol, date, eod, carry });
      if (r.warning) setError(r.warning);
      setCum((c) => c + (r.realized || 0));
      setCarry(eod === 'carry' && r.open ? { position: r.open, prevSig: r.prevSig } : { position: null, prevSig: r.prevSig });
      setRuns((prev) => [{ ...r, eod }, ...prev]);
      setDate((d) => nextWeekday(d)); // pre-fill next day; you still press Run
    } catch (e) {
      setError(e.message || 'Run failed.');
    }
    setBusy(false);
  };

  const open = carry?.position || runs[0]?.open || null;
  const openDesc = open ? `${open.dir > 0 ? 'LONG DEC' : 'SHORT JAN'} · avg ${open.avg} · ${open.lots} lot${open.lots > 1 ? 's' : ''}` : null;

  const badge = (a) => (a === 'BUY' ? 'bt-buy' : a === 'SELL' ? 'bt-sell' : a === 'CLOSE' ? 'bt-close' : 'bt-avg');

  const symbolOptions = useMemo(() => (symbols.length ? symbols : [symbol]), [symbols, symbol]);

  return (
    <div className="card pos-page">
      <div className="pos-head">
        <h1>History checker</h1>
        <Link className="btn btn-sm btn-line" to="/home">Terminal</Link>
      </div>
      <p className="sub">Signal from the underlying (5-min UT Bot) → <b>BUY = long Dec future</b>, <b>SELL = short Jan future</b>. Book +₹3,000 · average at −₹5,000 (1st) and −₹10,000 (2nd), max 2. Run one day at a time; carry forward to continue the next day manually.</p>

      <div className="bt-controls">
        <label>Script<select value={symbol} onChange={(e) => setSymbol(e.target.value)}>{symbolOptions.map((s) => <option key={s} value={s}>{s}</option>)}</select></label>
        <label>Date<input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></label>
        <label className="bt-radio">At EOD
          <span><label><input type="radio" name="eod" checked={eod === 'close'} onChange={() => setEod('close')} /> Close all</label>
          <label><input type="radio" name="eod" checked={eod === 'carry'} onChange={() => setEod('carry')} /> Carry forward</label></span>
        </label>
        <button type="button" className="btn btn-sm" disabled={busy} onClick={run}>{busy ? 'Running…' : '▶ Run day'}</button>
        <button type="button" className="btn btn-sm btn-line" disabled={busy || !runs.length} onClick={reset}>Reset</button>
      </div>

      <Alert>{error}</Alert>

      <div className="bt-summary">
        <div><span className="muted">Cumulative realized</span><b className={cls(cum)}>{runs.length ? rs(cum) : '—'}</b></div>
        <div><span className="muted">Days run</span><b>{runs.length}</b></div>
        <div><span className="muted">Carried position</span><b className={open ? (open.dir > 0 ? 'pos' : 'neg') : ''}>{openDesc || 'none'}</b>{open && open.pnl != null && <span className={`small ${cls(open.pnl)}`}> ({rs(open.pnl)})</span>}</div>
      </div>

      {runs.map((r, i) => (
        <div className="bt-day" key={`${r.date}-${i}`}>
          <div className="bt-day-h">
            <b>{r.date}</b>
            <span className="muted">{r.eod === 'carry' ? 'carry forward' : 'closed at EOD'}</span>
            <span className="muted">{r.trades.length} trade{r.trades.length === 1 ? '' : 's'}</span>
            <span className={`bt-day-pnl ${cls(r.realized)}`}>Day realized {rs(r.realized)}</span>
            {r.open && <span className="muted">· open: {r.open.dir > 0 ? 'LONG DEC' : 'SHORT JAN'} @ {r.open.avg} ({r.open.lots}l)</span>}
          </div>
          {r.trades.length === 0 ? <div className="muted small" style={{ padding: '6px 2px' }}>No trades (no signal / no data).</div> : (
            <div className="pos-scroll">
              <table className="pos-table">
                <thead><tr><th>Time</th><th>Action</th><th>Contract</th><th className="num">Price</th><th className="num">Lots</th><th className="num">P&amp;L</th><th>Reason</th></tr></thead>
                <tbody>
                  {r.trades.map((t, j) => (
                    <tr key={j}>
                      <td className="when">{t.time}</td>
                      <td><span className={`bt-tag ${badge(t.action)}`}>{t.action}</span></td>
                      <td>{t.contract}</td>
                      <td className="num">{t.price}</td>
                      <td className="num">{t.lots}</td>
                      <td className={`num ${cls(t.pnl)}`}>{t.pnl == null ? '—' : rs(t.pnl)}</td>
                      <td className="reason">{t.reason}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      ))}

      {!runs.length && <div className="empty">Pick a script and date, then Run. Each run simulates one trading day; choose “Carry forward” to continue into the next day.</div>}
    </div>
  );
}
