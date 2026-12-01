#!/usr/bin/env python3
"""R5 Part B: locked trend-entry/exit portfolio research (aturan dikunci di amandemen R5, 1 Des 2026).

Ditulis ulang (1 Des 2026, sebelum hasil Part B pernah keluar) untuk memperbaiki bug implementasi
versi pertama, TANPA mengubah aturan yang dikunci:
- pemilihan kombinasi di B-DISC memakai Calmar akun (versi awal tanpa sengaja memakai return);
- rumus CAGR (versi awal salah urutan operasi);
- U-WIDE memakai harga terkoreksi `price_adjustments.json` (lewat loader R1-B), sesuai B.4;
- E3 dihitung sekali per akhir bulan (versi awal mengulang per ticker → sinyal ganda);
- CI95 selisih vs masuk acak memakai varians kedua kelompok;
- pembersihan data U-LONG: bar lonjakan-balik (|ret| >= 35% lalu besoknya berbalik) dibuang, dan
  lompatan permanen |ret| >= 50% dianggap pergantian skala (histori sebelumnya disesuaikan).
  Daftar lengkap ditulis ke output/research_r5/part_b_data_cleaning.csv.
"""
from __future__ import annotations

import json
import math
import sys
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd

from trend_market import DEFINITION_COLUMNS, OUT, add_market_indicators, load_ihsg, run as run_market

ROOT = Path(__file__).resolve().parents[2]
LONG_DIR = ROOT / "data" / "stocks"
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))

PERIODS = {
    "B-DISC": ("2004-01-01", "2012-12-31", "long", 10_000_000_000),
    "B-VAL1": ("2013-01-01", "2020-12-31", "long", 10_000_000_000),
    "B-VAL2": ("2021-09-02", "2026-11-30", "wide", 30_000_000_000),
}
START_CAPITAL = 18_000_000.0
SLOT_COUNT = 4
SIDE_FEE = 0.004
RANDOM_SEED = 20261201
RANDOM_PER_TRADE = 200
CATASTROPHIC = 0.85


# ---------------------------------------------------------------- data
def clean_long(t: str, d: pd.DataFrame, log: list) -> pd.DataFrame:
    d = d.sort_values("date").reset_index(drop=True)
    for _ in range(20):  # buang bar lonjakan-balik berulang
        r = d["close"].pct_change()
        rn = d["close"].shift(-1) / d["close"] - 1
        bad = (r.abs() >= 0.35) & (np.sign(rn) == -np.sign(r)) & (((1 + r) * (1 + rn) - 1).abs() <= 0.25)
        if not bad.any():
            break
        for i in d.index[bad]:
            log.append({"ticker": t, "date": d.at[i, "date"].date(), "action": "drop_spike", "ret": round(float(r[i]), 3)})
        d = d[~bad].reset_index(drop=True)
    r = d["close"].pct_change()
    for i in d.index[r.abs() >= 0.50]:
        f = float(1 + r[i])
        d.loc[: i - 1, ["open", "high", "low", "close"]] *= f
        d.loc[: i - 1, "volume"] /= f
        log.append({"ticker": t, "date": d.at[i, "date"].date(), "action": "rescale_before", "ret": round(float(r[i]), 3)})
    return d


def indicators(df: pd.DataFrame) -> pd.DataFrame:
    out = df.sort_values("date").reset_index(drop=True).copy()
    c = out["close"]
    out["sma50"] = c.rolling(50, min_periods=50).mean()
    out["sma200"] = c.rolling(200, min_periods=200).mean()
    out["ret126"] = c / c.shift(126) - 1
    out["high55"] = c.rolling(55, min_periods=55).max()
    out["low20"] = c.rolling(20, min_periods=20).min()
    prev = c.shift(1)
    tr = pd.concat([out["high"] - out["low"], (out["high"] - prev).abs(), (out["low"] - prev).abs()], axis=1).max(axis=1)
    out["atr20"] = tr.rolling(20, min_periods=20).mean()
    out["liquidity20"] = (c * out["volume"]).shift(1).rolling(20, min_periods=20).mean()
    cond = (c > out["sma50"]) & (out["sma50"] > out["sma200"]) & (out["sma50"] > out["sma50"].shift(20))
    out["e2_first"] = cond & (~cond.shift(1).rolling(5, min_periods=5).max().fillna(1).astype(bool))
    return out


def load_universe(kind: str) -> dict[str, pd.DataFrame]:
    frames: dict[str, pd.DataFrame] = {}
    if kind == "long":
        log: list = []
        for path in sorted(LONG_DIR.glob("*.csv")):
            if path.stem == "IHSG":
                continue
            raw = pd.read_csv(path)
            if "close" not in raw.columns:
                continue
            raw["date"] = pd.to_datetime(raw["date"])
            for col in ["open", "high", "low", "close", "volume"]:
                raw[col] = pd.to_numeric(raw[col], errors="coerce")
            raw = raw[["date", "open", "high", "low", "close", "volume"]].dropna(subset=["date", "close"])
            raw = raw[raw["close"] > 0]
            frames[path.stem] = indicators(clean_long(path.stem, raw, log))
        OUT.mkdir(parents=True, exist_ok=True)
        pd.DataFrame(log).to_csv(OUT / "part_b_data_cleaning.csv", index=False)
    else:
        import load_data as L  # loader R1-B, sudah menerapkan price_adjustments.json

        raw = L.load_prices(adjusted=True)
        raw["date"] = pd.to_datetime(raw["date"])
        for t, g in raw.groupby("ticker", sort=True):
            g = g[["date", "open", "high", "low", "close", "volume"]].dropna(subset=["close"])
            if len(g) >= 60:
                frames[str(t)] = indicators(g[g["close"] > 0])
    return frames


def load_market_filter() -> tuple[pd.Series, str]:
    path = OUT / "part_a_summary.json"
    payload = json.loads(path.read_text()) if path.exists() else run_market()
    selected = payload["filter_for_part_b"]
    market = add_market_indicators(load_ihsg())
    column = DEFINITION_COLUMNS[selected]
    return market.set_index("date")[column].fillna(False).astype(bool), selected


# ---------------------------------------------------------------- signals
def build_signals(frames, entry_mode, start, end, liq, mkt) -> tuple[list[tuple], list[tuple]]:
    """Return (signals, random_pool); item = (ticker, trigger_i, entry_i, rank)."""
    s_ts, e_ts = pd.Timestamp(start), pd.Timestamp(end)
    signals, pool = [], []
    for t, df in frames.items():
        on = mkt.reindex(df["date"], method="ffill").fillna(False).to_numpy()
        ok = ((df["date"] >= s_ts) & (df["date"] <= e_ts) & (df["liquidity20"] >= liq)).to_numpy() & on
        ok[-1] = False  # butuh hari t+1
        ok &= np.r_[df["date"].to_numpy()[1:] <= np.datetime64(e_ts), False]
        rank = df["ret126"].fillna(-np.inf).to_numpy()
        idx = np.where(ok)[0]
        pool += [(t, i, i + 1, rank[i]) for i in idx]
        if entry_mode == "E1":
            hit = (df["close"] >= df["high55"]) & df["high55"].notna()
        elif entry_mode == "E2":
            hit = df["e2_first"]
        else:
            continue
        hit = hit.to_numpy() & ok
        signals += [(t, i, i + 1, rank[i]) for i in np.where(hit)[0]]
    if entry_mode == "E3":
        dates = sorted({d for df in frames.values() for d in df["date"] if s_ts <= d <= e_ts})
        month_end = pd.Series(dates).groupby(pd.Series(dates).dt.to_period("M")).max().tolist()
        pos = {t: dict(zip(df["date"], range(len(df)))) for t, df in frames.items()}
        for me in month_end:
            if not bool(mkt.reindex([me], method="ffill").fillna(False).iloc[0]):
                continue
            best = None
            for t, df in frames.items():
                i = pos[t].get(me)
                if i is None or i + 1 >= len(df):
                    continue
                r = df.iloc[i]
                if r.liquidity20 >= liq and r.close > r.sma200 and pd.notna(r.ret126):
                    if best is None or (r.ret126, t) > (best[0], best[1]):
                        best = (float(r.ret126), t, i)
            if best:
                _, t, i = best
                df = frames[t]
                if df["date"].iloc[i + 1] <= e_ts:
                    signals.append((t, i, i + 1, best[0]))
    return signals, pool


# ---------------------------------------------------------------- exits
def exit_reason(df, j, entry_price, peak, exit_mode, on, use_market_off=True):
    r = df.iloc[j]
    if use_market_off and j >= 1 and not on[j - 1]:
        return "market_off"
    if r.close <= entry_price * CATASTROPHIC:
        return "catastrophic_-15%"
    if exit_mode == "X1" and pd.notna(r.sma50) and r.close < r.sma50:
        return "X1_MA50"
    if exit_mode == "X2" and pd.notna(r.atr20) and r.close < peak - 3 * r.atr20:
        return "X2_ATR3"
    if exit_mode == "X3" and pd.notna(r.low20) and r.close <= r.low20:
        return "X3_DONCHIAN20"
    return None


def standalone_trade(df, on, entry_i, exit_mode, end_ts, side_fee, use_market_off=True) -> float | None:
    ep = float(df["close"].iat[entry_i])
    peak = ep
    last = entry_i
    for j in range(entry_i + 1, len(df)):
        if df["date"].iat[j] > end_ts:
            break
        peak = max(peak, float(df["close"].iat[j]))
        last = j
        if exit_reason(df, j, ep, peak, exit_mode, on, use_market_off):
            return float(df["close"].iat[j]) / ep - 1 - 2 * side_fee
    return float(df["close"].iat[last]) / ep - 1 - 2 * side_fee


# ---------------------------------------------------------------- portfolio
def run_portfolio(frames, mkt, entry_mode, exit_mode, start, end, liq, fixed_slots=False,
                  side_fee=SIDE_FEE, use_market_off=True, with_random=True) -> dict[str, Any]:
    s_ts, e_ts = pd.Timestamp(start), pd.Timestamp(end)
    signals, pool = build_signals(frames, entry_mode, start, end, liq, mkt)
    on_map = {t: mkt.reindex(df["date"], method="ffill").fillna(False).to_numpy() for t, df in frames.items()}
    pos_of = {t: dict(zip(df["date"], range(len(df)))) for t, df in frames.items()}
    by_entry: dict[pd.Timestamp, list] = {}
    for t, i, ei, rk in signals:
        by_entry.setdefault(frames[t]["date"].iat[ei], []).append((t, ei, rk))
    calendar = sorted({d for df in frames.values() for d in df["date"] if s_ts <= d <= e_ts})
    cash, openp, trades, eq_rows = START_CAPITAL, [], [], []

    def px(t, d):
        j = pos_of[t].get(d)
        return None if j is None else float(frames[t]["close"].iat[j])

    for d in calendar:
        for p in list(openp):
            j = pos_of[p["ticker"]].get(d)
            if j is None:
                continue
            df = frames[p["ticker"]]
            p["peak"] = max(p["peak"], float(df["close"].iat[j]))
            reason = exit_reason(df, j, p["entry_price"], p["peak"], exit_mode, on_map[p["ticker"]], use_market_off)
            if reason:
                gross = p["shares"] * float(df["close"].iat[j])
                cash += gross * (1 - side_fee)
                trades.append({**p, "exit_date": d, "exit_price": float(df["close"].iat[j]), "reason": reason,
                               "pnl": gross * (1 - side_fee) - p["outflow"],
                               "net_ret": float(df["close"].iat[j]) / p["entry_price"] - 1 - 2 * side_fee})
                openp.remove(p)
        for t, ei, rk in sorted(by_entry.get(d, []), key=lambda x: (-x[2], x[0])):
            if len(openp) >= SLOT_COUNT or t in {p["ticker"] for p in openp}:
                continue
            price = px(t, d)
            if not price or price <= 0:
                continue
            mtm = sum(p["shares"] * (px(p["ticker"], d) or p["last_px"]) for p in openp)
            budget = START_CAPITAL / SLOT_COUNT if fixed_slots else (cash + mtm) / SLOT_COUNT
            lots = math.floor(budget / (price * 100))
            while lots > 0 and lots * 100 * price * (1 + side_fee) > cash:
                lots -= 1
            if lots < 1:
                continue
            shares = lots * 100
            outflow = shares * price * (1 + side_fee)
            cash -= outflow
            openp.append({"ticker": t, "entry_date": d, "entry_price": price, "shares": shares, "outflow": outflow,
                          "peak": price, "last_px": price})
        for p in openp:
            v = px(p["ticker"], d)
            if v:
                p["last_px"] = v
        eq_rows.append({"date": d, "equity": cash + sum(p["shares"] * p["last_px"] for p in openp), "open_count": len(openp)})
    for p in list(openp):  # tutup di akhir periode
        gross = p["shares"] * p["last_px"]
        cash += gross * (1 - side_fee)
        trades.append({**p, "exit_date": e_ts, "exit_price": p["last_px"], "reason": "period_end",
                       "pnl": gross * (1 - side_fee) - p["outflow"], "net_ret": p["last_px"] / p["entry_price"] - 1 - 2 * side_fee})

    eq = pd.DataFrame(eq_rows)
    curve = eq["equity"] / START_CAPITAL
    max_dd = float((curve / curve.cummax() - 1).min()) if len(curve) else 0.0
    years = max(len(eq) / 252, 1 / 252)
    final = cash
    cagr = (final / START_CAPITAL) ** (1 / years) - 1 if final > 0 else -1.0
    pnl = np.array([t["pnl"] for t in trades], dtype=float)
    gp, gl = pnl[pnl > 0].sum(), -pnl[pnl < 0].sum()
    rets = np.array([t["net_ret"] for t in trades], dtype=float)
    m: dict[str, Any] = {
        "final_equity": final, "return": final / START_CAPITAL - 1, "cagr": cagr, "max_dd": max_dd,
        "calmar": cagr / abs(max_dd) if max_dd < 0 else float("inf"),
        "profit_factor": float(gp / gl) if gl > 0 else float("inf"),
        "trade_count": len(trades), "avg_trade": float(rets.mean()) if len(rets) else 0.0,
        "win_rate": float((rets > 0).mean()) if len(rets) else 0.0,
        "after_5_best_pnl": float(final - START_CAPITAL - np.sort(pnl)[::-1][:5].sum()) if len(pnl) else 0.0,
        "avg_hold_days": float(np.mean([(t["exit_date"] - t["entry_date"]).days for t in trades])) if trades else 0.0,
    }
    ih = load_ihsg()
    ih = ih[(ih.date >= s_ts) & (ih.date <= e_ts)]
    m["ihsg_return"] = float(ih.close.iloc[-1] / ih.close.iloc[0] - 1)
    ur = []
    for df in frames.values():
        q = df[(df.date >= s_ts) & (df.date <= e_ts)]
        if len(q) > 1 and q["date"].iat[0] <= s_ts + pd.Timedelta(days=10):
            ur.append(float(q.close.iat[-1] / q.close.iat[0] - 1))
    m["universe_return"] = float(np.mean(ur)) if ur else 0.0
    m["universe_n"] = len(ur)
    if with_random and len(rets) > 1 and pool:
        rng = np.random.default_rng(RANDOM_SEED)
        pick = rng.integers(0, len(pool), size=len(rets) * RANDOM_PER_TRADE)
        rr = []
        for k in pick:
            t, i, ei, _ = pool[k]
            v = standalone_trade(frames[t], on_map[t], ei, exit_mode, e_ts, side_fee, use_market_off)
            if v is not None:
                rr.append(v)
        rr = np.array(rr)
        diff = rets.mean() - rr.mean()
        se = math.sqrt(rets.var(ddof=1) / len(rets) + rr.var(ddof=1) / len(rr))
        m.update({"random_avg_trade": float(rr.mean()), "diff_vs_random": float(diff), "diff_ci95_lower": float(diff - 1.96 * se)})
    return {"metrics": m, "trades": trades, "equity": eq}


def verdict(m: dict[str, Any]) -> dict[str, Any]:
    h1 = m["profit_factor"] >= 1.5 and m["return"] > 0
    h2 = m["return"] > m["ihsg_return"] and m["return"] > m["universe_return"]
    h3 = m.get("diff_vs_random", -1) >= 0.005 and m.get("diff_ci95_lower", -1) > 0
    h4 = m["after_5_best_pnl"] > 0
    h5 = m["max_dd"] >= -0.35
    label = "KANDIDAT FORWARD" if all([h1, h2, h3, h4, h5]) else "LEMAH" if (h1 and h5) else "TIDAK LAYAK"
    return {"H1": h1, "H2": h2, "H3": h3, "H4": h4, "H5": h5, "verdict": label}


def run() -> dict:
    OUT.mkdir(parents=True, exist_ok=True)
    mkt, filter_name = load_market_filter()
    out: dict[str, Any] = {"filter": filter_name}
    s, e, kind, liq = PERIODS["B-DISC"]
    frames = load_universe(kind)
    rows = []
    for em in ["E1", "E2", "E3"]:
        for xm in ["X1", "X2", "X3"]:
            r = run_portfolio(frames, mkt, em, xm, s, e, liq, with_random=False)
            rows.append({"entry_mode": em, "exit_mode": xm, **r["metrics"]})
            print("B-DISC", em, xm, {k: round(v, 3) if isinstance(v, float) else v for k, v in r["metrics"].items()}, flush=True)
    disc = pd.DataFrame(rows).sort_values(["calmar", "final_equity"], ascending=False)
    disc.to_csv(OUT / "part_b_combinations.csv", index=False)
    em, xm = disc.iloc[0]["entry_mode"], disc.iloc[0]["exit_mode"]
    out["selected_combo"] = f"{em}+{xm}"
    results = {}
    for period in ["B-DISC", "B-VAL1", "B-VAL2"]:
        s, e, kind, liq = PERIODS[period]
        if period == "B-VAL2":
            frames = load_universe("wide")
        r = run_portfolio(frames, mkt, em, xm, s, e, liq)
        r["metrics"]["verdict"] = verdict(r["metrics"])
        sens = {}
        for name, kw in {"slot_tetap_4_5jt": {"fixed_slots": True}, "tanpa_exit_pasar_padam": {"use_market_off": False},
                         "biaya_0_4": {"side_fee": 0.002}, "biaya_1_2": {"side_fee": 0.006}}.items():
            sm = run_portfolio(frames, mkt, em, xm, s, e, liq, with_random=False, **kw)["metrics"]
            sens[name] = {k: sm[k] for k in ["return", "cagr", "max_dd", "profit_factor", "trade_count"]}
        if kind == "long":
            for liq2 in [5e9, 20e9]:
                sm = run_portfolio(frames, mkt, em, xm, s, e, liq2, with_random=False)["metrics"]
                sens[f"likuiditas_{int(liq2/1e9)}M"] = {k: sm[k] for k in ["return", "cagr", "max_dd", "profit_factor", "trade_count"]}
        r["metrics"]["sensitivity"] = sens
        results[period] = r["metrics"]
        pd.DataFrame(r["trades"]).to_csv(OUT / f"part_b_trades_{period}.csv", index=False)
        r["equity"].to_csv(OUT / f"part_b_equity_{period}.csv", index=False)
        print(period, {k: (round(v, 3) if isinstance(v, float) else v) for k, v in r["metrics"].items() if k != "sensitivity"}, flush=True)
    out["results"] = results
    (OUT / "part_b_summary.json").write_text(json.dumps(out, indent=2, default=str), encoding="utf-8")
    return out


if __name__ == "__main__":
    run()
