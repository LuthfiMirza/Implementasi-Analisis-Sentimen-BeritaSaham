#!/usr/bin/env python3
"""R6: keranjang 10 saham terkuat (rebalance bulanan) + filter tren IHSG MA50>MA200.

Aturan dikunci di docs/research/R6_PLAN_keranjang_momentum_filter_tren.md (commit cb98f8c) sebelum
skrip ini dijalankan.
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))
from trend_market import OUT, add_market_indicators, load_ihsg  # noqa: E402
from trend_stocks import load_universe  # noqa: E402

PERIODS = {
    "P1_2004_2012": ("2004-01-01", "2012-12-31", "long", 10e9),
    "P2_2013_2020": ("2013-01-01", "2020-12-31", "long", 10e9),
    "P3_2021_2026": ("2021-09-02", "2026-11-30", "wide", 30e9),
}
CAPITAL = 18_000_000.0
SEED = 20261201
N_RANDOM = 200


def panels(frames: dict[str, pd.DataFrame]):
    close = pd.DataFrame({t: df.set_index("date")["close"] for t, df in frames.items()}).sort_index()
    eligible = pd.DataFrame({
        t: (df.set_index("date")["close"] > df.set_index("date")["sma200"]) & df.set_index("date")["ret126"].notna()
        for t, df in frames.items()
    }).reindex(close.index).fillna(False)
    liq = pd.DataFrame({t: df.set_index("date")["liquidity20"] for t, df in frames.items()}).reindex(close.index)
    mom = pd.DataFrame({t: df.set_index("date")["ret126"] for t, df in frames.items()}).reindex(close.index)
    return close, eligible, liq, mom


def simulate(close, eligible, liq, mom, market_on, start, end, liq_min, n=10, side_fee=0.004,
             use_filter=True, rng: np.random.Generator | None = None):
    days = close.index[(close.index >= start) & (close.index <= end)]
    cl = close.loc[days]
    mon = market_on.reindex(days, method="ffill").fillna(False).to_numpy() if use_filter else np.ones(len(days), bool)
    month = pd.Series(days).dt.to_period("M").to_numpy()
    is_month_end = np.r_[month[1:] != month[:-1], True]
    cash, hold = CAPITAL, {}  # ticker -> shares (pecahan diperbolehkan)
    pending = None  # target list untuk dieksekusi di close hari ini
    equity, contrib = [], {}
    last_px = {}
    for k, d in enumerate(days):
        px = cl.iloc[k]
        for t in list(hold):
            if pd.notna(px.get(t)):
                last_px[t] = float(px[t])
        if pending is not None:
            target = pending
            pending = None
            value = cash + sum(s * last_px[t] for t, s in hold.items())
            # jual yang tidak lagi terpilih
            for t in [t for t in hold if t not in target]:
                proceeds = hold[t] * last_px[t] * (1 - side_fee)
                contrib[t] = contrib.get(t, 0.0) + proceeds
                cash += proceeds
                del hold[t]
            # beli yang baru (alokasi 1/n dari nilai portofolio saat ini)
            per = value / n
            for t in target:
                if t in hold or pd.isna(px.get(t)):
                    continue
                spend = min(per, cash)
                if spend <= 0:
                    break
                hold[t] = spend / (1 + side_fee) / float(px[t])
                last_px[t] = float(px[t])
                contrib[t] = contrib.get(t, 0.0) - spend
                cash -= spend
        # keputusan di close hari ini -> dieksekusi besok
        if k + 1 < len(days):
            if not mon[k] and hold:
                pending = []
            elif is_month_end[k]:
                if not mon[k]:
                    pending = []
                else:
                    ok = eligible.loc[d] & (liq.loc[d] >= liq_min) & cl.iloc[k].notna()
                    cand = mom.loc[d][ok].dropna()
                    if rng is None:
                        pick = sorted(cand.index, key=lambda t: (-cand[t], t))[:n]
                    else:
                        pick = list(rng.choice(cand.index.to_numpy(), size=min(n, len(cand)), replace=False)) if len(cand) else []
                    pending = pick
        equity.append(cash + sum(s * last_px[t] for t, s in hold.items()))
    for t, s in hold.items():  # nilai akhir dihitung sebagai likuidasi (biaya jual)
        contrib[t] = contrib.get(t, 0.0) + s * last_px[t] * (1 - side_fee)
    final = cash + sum(s * last_px[t] * (1 - side_fee) for t, s in hold.items())
    eq = pd.Series(equity, index=days)
    eq.iloc[-1] = final
    return eq, contrib


def stats(eq: pd.Series) -> dict:
    years = len(eq) / 252
    cagr = (eq.iloc[-1] / CAPITAL) ** (1 / years) - 1
    dd = float((eq / eq.cummax() - 1).min())
    return {"final": float(eq.iloc[-1]), "return": float(eq.iloc[-1] / CAPITAL - 1), "cagr": float(cagr), "max_dd": dd,
            "calmar": float(cagr / abs(dd)) if dd < 0 else float("inf")}


def ihsg_curves(start, end, mkt_df):
    p = mkt_df[(mkt_df.date >= start) & (mkt_df.date <= end)].set_index("date")
    r = p["close"].pct_change().fillna(0.0)
    bh = CAPITAL * (1 + r).cumprod()
    pos = p["ma50_gt_ma200"].astype(bool).shift(2, fill_value=False).astype(int)  # sinyal t, beli close t+1
    sw = pos.diff().abs().fillna(0)
    flt = CAPITAL * (1 + np.where(pos == 1, r, 0.0) - sw * 0.004).cumprod()
    return pd.Series(bh, index=p.index), pd.Series(flt, index=p.index)


def main():
    mkt_df = add_market_indicators(load_ihsg())
    market_on = mkt_df.set_index("date")["ma50_gt_ma200"].fillna(False).astype(bool)
    out, curves = {}, {}
    cache = {}
    for name, (s, e, kind, liqmin) in PERIODS.items():
        if kind not in cache:
            cache[kind] = panels(load_universe(kind))
        close, elig, liq, mom = cache[kind]
        main_eq, contrib = simulate(close, elig, liq, mom, market_on, s, e, liqmin)
        res = {"S-MAIN": stats(main_eq)}
        profit = sorted(((v, t) for t, v in contrib.items()), reverse=True)
        res["S-MAIN"]["top3_contributors"] = [(t, round(v / 1e6, 2)) for v, t in profit[:3]]
        res["S-MAIN"]["profit_without_top3"] = float(main_eq.iloc[-1] - CAPITAL - sum(v for v, _ in profit[:3] if v > 0))
        res["S-MAIN"]["n_stocks_held"] = len(contrib)
        for vname, kw in {"V-N8": {"n": 8}, "V-N15": {"n": 15}, "V-NOFILTER": {"use_filter": False},
                          "V-FEE0.2": {"side_fee": 0.002}, "V-FEE0.6": {"side_fee": 0.006}}.items():
            res[vname] = stats(simulate(close, elig, liq, mom, market_on, s, e, liqmin, **kw)[0])
        bh, flt = ihsg_curves(s, e, mkt_df)
        res["IHSG_BUYHOLD"], res["IHSG_FILTER"] = stats(bh), stats(flt)
        rc = []
        for i in range(N_RANDOM):
            rc.append(stats(simulate(close, elig, liq, mom, market_on, s, e, liqmin, rng=np.random.default_rng(SEED + i))[0])["cagr"])
        rc = np.array(rc)
        m = res["S-MAIN"]
        res["RANDOM"] = {"cagr_p25": float(np.percentile(rc, 25)), "cagr_median": float(np.median(rc)),
                         "cagr_p75": float(np.percentile(rc, 75)), "main_percentile": float((rc < m["cagr"]).mean() * 100)}
        g = {"G1_cagr_gt_ihsg": m["cagr"] > res["IHSG_BUYHOLD"]["cagr"],
             "G2_calmar_gt_ihsg": m["calmar"] > res["IHSG_BUYHOLD"]["calmar"],
             "G3_dd_ge_-35": m["max_dd"] >= -0.35,
             "G4_ge_random_p75": m["cagr"] >= res["RANDOM"]["cagr_p75"],
             "G5_profit_without_top3": m["profit_without_top3"] > 0}
        res["gates"] = g
        out[name] = res
        curves[name] = pd.DataFrame({"S_MAIN": main_eq, "IHSG": bh.reindex(main_eq.index), "IHSG_FILTER": flt.reindex(main_eq.index)})
        print(f"\n=== {name} ===")
        for k in ["S-MAIN", "V-N8", "V-N15", "V-NOFILTER", "V-FEE0.2", "V-FEE0.6", "IHSG_BUYHOLD", "IHSG_FILTER"]:
            v = res[k]
            print(f"  {k:13s} Rp18jt->Rp{v['final']/1e6:6.1f}jt  CAGR {v['cagr']*100:6.1f}%  maxDD {v['max_dd']*100:6.1f}%  Calmar {v['calmar']:.2f}")
        print("  RANDOM:", {k: round(v * 100, 1) if k != "main_percentile" else round(v) for k, v in res["RANDOM"].items()})
        print("  top3:", m["top3_contributors"], "| tanpa top3: Rp", round(m["profit_without_top3"] / 1e6, 2), "jt | saham dipegang:", m["n_stocks_held"])
        print("  gates:", g)
    for p in ["P2_2013_2020", "P3_2021_2026"]:
        pass
    ok = [all(out[p]["gates"].values()) for p in ["P2_2013_2020", "P3_2021_2026"]]
    def lemah(p):
        gg = out[p]["gates"]
        return gg["G3_dd_ge_-35"] and sum(gg.values()) >= 3
    verdict = "LAYAK DIPAPER-TEST" if all(ok) else ("LEMAH" if all(lemah(p) for p in ["P2_2013_2020", "P3_2021_2026"]) else "TIDAK LAYAK")
    out["verdict"] = verdict
    print("\nVONIS:", verdict)
    (OUT / "r6_summary.json").write_text(json.dumps(out, indent=2, default=str))
    for k, c in curves.items():
        c.to_csv(OUT / f"r6_equity_{k}.csv")


if __name__ == "__main__":
    main()
