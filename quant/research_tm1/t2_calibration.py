"""T2: gerbang reproduksi (amandemen TM1-A1 §A1.7). Fungsi riset lama dipakai apa adanya pada snapshot beku."""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
for sub in ["", "research_r1", "research_r5", "forward_basket", "drawdown_bounce_tracker"]:
    sys.path.insert(0, str(ROOT / "quant" / sub))
sys.path.insert(0, str(HERE))

import data as D  # noqa: E402
import engine as E  # noqa: E402
import signals as S  # noqa: E402
import load_data as L  # noqa: E402
import rules as R  # noqa: E402
import run_r1b as B  # noqa: E402
import run_r4 as R4  # noqa: E402
from portfolio import PortfolioConfig, simulate_portfolio  # noqa: E402
import basket_momentum as BM  # noqa: E402
import trend_market as TM  # noqa: E402
import trend_stocks as TS  # noqa: E402
import run_patterns as P  # noqa: E402
from exit_engine import evaluate_exit  # noqa: E402

OUT = ROOT / "output" / "research_tm1"


def check(name, got, target, tol, rel=False):
    diff = abs(got / target - 1) if rel else abs(got - target)
    return {"uji": name, "hasil": round(float(got), 4), "acuan": target, "toleransi": f"{tol:.1%}" if rel else tol,
            "lulus": bool(diff <= tol)}


def gate_s1(frames):
    sigs = B._collect_universe_signals(list(R.U1_TICKERS), frames, True)
    cal = sorted({d for g in frames.values() for d in g["date"] if B.OOS_START <= d <= B.OOS_MAX_EXIT})
    res = simulate_portfolio(sigs, frames, cal, cfg=PortfolioConfig(sl_rule="D-close"), max_exit_date=B.OOS_MAX_EXIT)
    m = res["metrics"]
    # mesin sinyal TM1 dengan warm-up asli R1-B (20)
    assert S.NO_DRAWDOWN_ASAL == set(R.U1_TICKERS) - set(R.COMBINED_RULE_TICKERS)
    mine = set()
    for t in R.U1_TICKERS:
        g = S.indicators(frames[t])
        mask = S.s1(g, t not in S.NO_DRAWDOWN_ASAL).to_numpy() & (np.arange(len(g)) >= 20) & (np.arange(len(g)) < len(g) - 1)
        mine |= {(t, d) for d in g.date[mask] if B.OOS_START <= d <= B.OOS_END}
    ref = {(s.ticker, s.trigger_date) for s in sigs}
    return [check("S1 trade portofolio R1-B", m["n_trades"], 611, 0.02, rel=True),
            check("S1 rata-rata net %", m["avg_net_ret_pct"], -0.440, 0.05),
            check("S1 sinyal mentah mesin TM1", len(mine), 1419, 0.01, rel=True)], \
        {"s1_sinyal_hanya_tm1": len(mine - ref), "s1_sinyal_hanya_r1b": len(ref - mine), "s1_pf": m.get("profit_factor")}


def gate_s2(frames):
    start, end = R4.PERIODS["all"]
    sigs = R4._collect_signals(R4.U1, frames, start, end)
    max_exit = R4._max_exit_date(end)
    ihsg = L.load_ihsg()
    cal = sorted(d for d in ihsg["date"].tolist() if start <= d <= max_exit)
    m = simulate_portfolio(sigs, frames, cal, PortfolioConfig(sl_rule="D-close", priority_mode="momentum_rsi"),
                           max_exit_date=max_exit)["metrics"]
    mine = set()
    for t in R4.U1:
        g = S.indicators(frames[t])
        mask = S.s2(g).to_numpy() & (np.arange(len(g)) >= 150) & (np.arange(len(g)) < len(g) - 1)
        mine |= {(t, d) for d in g.date[mask] if start <= d <= end}
    ref = {(s.ticker, s.trigger_date) for s in sigs}
    return [check("S2 trade portofolio R4", m["n_trades"], 404, 0.02, rel=True),
            check("S2 rata-rata net %", m["avg_net_ret_pct"], 0.79, 0.05),
            check("S2 sinyal mentah R4", len(sigs), 1017, 0.01, rel=True)], \
        {"s2_sinyal_hanya_tm1": len(mine - ref), "s2_sinyal_hanya_r4": len(ref - mine), "s2_pf": m.get("profit_factor")}


def gate_s56(frames):
    rows, info = [], {}
    prepared = {t: S.indicators(g) for t, g in frames.items()}
    for key, pat in [("S5", "A"), ("S6", "B")]:
        ref, ref_open = set(), 0
        for t, g in frames.items():
            if len(g) < 80:
                continue
            f = P.features(g.assign(date=pd.to_datetime(g.date)))
            last = -99
            for i in np.where(f[pat].to_numpy())[0]:
                if i - last < P.COOLDOWN:
                    continue
                last = i
                if i + 1 + P.HOLD < len(f):
                    ref.add((t, str(f.at[i, "date"].date())))
                else:
                    ref_open += 1
        tr, unfinished = E.strategy_trades(key, prepared)
        mine = set(zip(tr.ticker, tr.signal_date))
        # P1/P2 menutup seluruh rentang kecuali celah libur 30-31 Des 2023..1 Jan 2024
        ok = mine == ref and unfinished == ref_open
        rows.append({"uji": f"{key} daftar sinyal vs run_patterns", "hasil": len(mine), "acuan": len(ref),
                     "toleransi": "identik", "lulus": bool(ok)})
        info[key] = {"hanya_tm1": len(mine - ref), "hanya_acuan": len(ref - mine), "belum_selesai": [unfinished, ref_open]}
    return rows, info


def gate_s7(frames):
    built = {}
    for t, g in sorted(frames.items()):
        g = g.assign(date=pd.to_datetime(g.date))[["date", "open", "high", "low", "close", "volume"]].dropna(subset=["close"])
        if len(g) >= 60:
            built[t] = TS.indicators(g[g["close"] > 0])
    market_on = TM.add_market_indicators(TM.load_ihsg()).set_index("date")["ma50_gt_ma200"].fillna(False).astype(bool)
    close, elig, liq, mom = BM.panels(built)
    s, e, _, liqmin = BM.PERIODS["P3_2021_2026"]
    st = BM.stats(BM.simulate(close, elig, liq, mom, market_on, s, e, liqmin)[0])
    return [check("S7 modal akhir Rp", st["final"], 39_384_927, 0.005, rel=True)], {"s7": st}


def daily_vs_15m(frames):
    """Info: exit mesin harian vs exit_engine 15m untuk sinyal S1-S4 sejak 26 Agu 2026."""
    conn = L.get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT stock_code t, bar_time, open, high, low, close FROM intraday_prices "
                        "WHERE `interval`='15m' AND bar_time >= '2026-08-26' AND bar_time < '2026-12-03' "
                        "AND MINUTE(bar_time) %% 15 = 0 AND SECOND(bar_time) = 0 ORDER BY stock_code, bar_time", ())
            raw = pd.DataFrame(cur.fetchall())
    finally:
        conn.close()
    for c in ["open", "high", "low", "close"]:
        raw[c] = raw[c].astype(float)
    bars = {t: g.set_index(pd.DatetimeIndex(g.bar_time))[["open", "high", "low", "close"]] for t, g in raw.groupby("t")}
    prepared = {t: S.indicators(g) for t, g in frames.items()}
    names = {"S1": "GABUNGAN", "S2": "MOMENTUM", "S3": "BOTTOM_REBOUND", "S4": "BOTTOM_TO_TOP"}
    out = {}
    for key, strat in names.items():
        for uni in ["asal", "luas"]:
            tr, _ = E.strategy_trades(key, prepared, universe=uni)
            tr = tr[tr.entry_date >= "2026-08-26"] if len(tr) else tr
            pairs, skipped = [], 0
            for r in tr.itertuples():
                b = bars.get(r.ticker)
                day = b[b.index.strftime("%Y-%m-%d") == r.entry_date] if b is not None else None
                if day is None or day.empty or abs(day["close"].iloc[-1] / r.entry - 1) > 0.05:
                    skipped += 1
                    continue
                res = evaluate_exit(b, r.entry_date, r.entry, strategy=strat,
                                    max_hold_days=10 if key in ("S1", "S2") else None)
                if res is None:
                    skipped += 1
                    continue
                pairs.append(((r.net + E.FEE) * 100, res["unrealized_pct"] * 100))
            if len(pairs) >= 3:
                a = np.array(pairs)
                out[f"{key}_{uni}"] = dict(n=len(a), dilewati=skipped, korelasi=round(float(np.corrcoef(a.T)[0, 1]), 3),
                                           rata_harian=round(float(a[:, 0].mean()), 3), rata_15m=round(float(a[:, 1].mean()), 3),
                                           selisih=round(float(a[:, 0].mean() - a[:, 1].mean()), 3),
                                           arah_sama=round(float((np.sign(a[:, 0]) == np.sign(a[:, 1])).mean()), 3))
            else:
                out[f"{key}_{uni}"] = dict(n=len(pairs), dilewati=skipped)
    return out


def main():
    frames = D.ticker_frames()
    rows, info = [], {}
    for gate in [gate_s1, gate_s2, gate_s56, gate_s7]:
        r, i = gate({t: g.copy() for t, g in frames.items()})
        rows += r
        info.update(i)
    report = {"snapshot_sha256": D.sha256(), "gerbang": rows, "lulus_semua": all(r["lulus"] for r in rows),
              "info": info, "harian_vs_15m": daily_vs_15m(frames)}
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / "t2_calibration.json").write_text(json.dumps(report, indent=2, default=str))
    print(pd.DataFrame(rows).to_string(index=False))
    print("LULUS SEMUA:", report["lulus_semua"])
    print(json.dumps(info, default=str))
    print(pd.DataFrame(report["harian_vs_15m"]).T.to_string())


if __name__ == "__main__":
    main()
