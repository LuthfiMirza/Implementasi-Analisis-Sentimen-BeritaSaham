#!/usr/bin/env python3
"""R7: varian rem risiko untuk keranjang momentum R6.

Aturan dikunci di docs/research/R7_PLAN_rem_risiko_keranjang.md (commit 0d00daa) sebelum dijalankan.
Simulator berbasis bobot target; eksekusi di close t+1; biaya per sisi atas nilai yang ditransaksikan.
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))
from basket_momentum import CAPITAL, PERIODS, ihsg_curves, stats  # noqa: E402
from trend_market import OUT, add_market_indicators, load_ihsg  # noqa: E402
from trend_stocks import load_universe  # noqa: E402

SEED = 20261201
N_RANDOM = 200
N = 10
FEE = 0.004
VARIANTS = {"BASE": set(), "A": {"A"}, "C": {"C"}, "D": {"D"}, "ALL": {"A", "C", "D"}}


def panels(frames):
    def wide(col):
        return pd.DataFrame({t: df.set_index("date")[col] for t, df in frames.items()}).sort_index()
    close = wide("close")
    p = {"close": close, "sma50": wide("sma50").reindex(close.index), "sma200": wide("sma200").reindex(close.index),
         "liq": wide("liquidity20").reindex(close.index), "mom": wide("ret126").reindex(close.index)}
    p["vol60"] = close.pct_change(fill_method=None).rolling(60, min_periods=40).std()
    p["elig"] = (p["close"] > p["sma200"]) & p["mom"].notna()
    return p


def simulate(P, mkt, start, end, liq_min, flags, rng=None, return_state=False, decide_last=False):
    days = P["close"].index[(P["close"].index >= start) & (P["close"].index <= end)]
    cl = P["close"].loc[days]
    m = mkt.reindex(days, method="ffill")
    trend = m["ma50_gt_ma200"].fillna(False).to_numpy()
    above50 = (m["close"] >= m["sma50"]).fillna(False).to_numpy()
    month = pd.Series(days).dt.to_period("M").to_numpy()
    month_end = np.r_[month[1:] != month[:-1], True]
    cash, hold, last = CAPITAL, {}, {}
    basis: dict[str, dict] = {}     # info saja (forward test): biaya beli rata-rata & tanggal masuk
    events: list[dict] = []         # info saja: catatan beli/jual (tanggal, saham, lembar, harga)
    base_w: dict[str, float] = {}   # bobot dasar keranjang (sebelum skala eksposur)
    level = 0.0                     # eksposur yang sudah diputuskan
    applied_level = 0.0             # eksposur yang sudah dieksekusi
    pending = None                  # (target_weights) dieksekusi di close hari ini
    eq = []
    for k, d in enumerate(days):
        px = cl.iloc[k]
        for t in hold:
            if pd.notna(px.get(t)):
                last[t] = float(px[t])
        if pending is not None:
            # Perbaikan (sebelum hasil dipakai): versi pertama menyamakan ulang bobot semua saham tiap
            # bulan, melanggar aturan R6 "saham yang tetap terpilih dibiarkan" -> BASE tidak
            # mereproduksi R6. Sekarang order dieksekusi per jenis.
            kind, payload = pending
            pending = None
            V = cash + sum(s * last[t] for t, s in hold.items())
            reason_tag = {"rebal": "rebalance", "scale": "rem_eksposur", "sell": "stop_saham"}[kind]
            if kind == "rebal" and not payload[0]:
                reason_tag = "filter_tren_mati"

            def adjust(t, want_value):
                nonlocal cash
                have = hold.get(t, 0.0) * last.get(t, 0.0)
                if have > want_value + 1:
                    sell = have - want_value
                    cash += sell * (1 - FEE)
                    sold = sell / last[t]
                    hold[t] -= sold
                    events.append({"date": str(d.date()), "ticker": t, "side": "sell", "shares": sold, "price": last[t], "reason": reason_tag})
                    if hold[t] * last[t] < 1:
                        del hold[t]
                        basis.pop(t, None)
                elif want_value > have + 1 and pd.notna(px.get(t)):
                    buy = min(want_value - have, cash)
                    if buy > 1:
                        got = buy / (1 + FEE) / float(px[t])
                        b = basis.setdefault(t, {"shares": 0.0, "cost": 0.0, "entry_date": str(d.date())})
                        b["shares"] += got
                        b["cost"] += got * float(px[t])
                        hold[t] = hold.get(t, 0.0) + got
                        last[t] = float(px[t])
                        cash -= buy
                        events.append({"date": str(d.date()), "ticker": t, "side": "buy", "shares": got, "price": float(px[t]), "reason": reason_tag})

            if kind == "rebal":
                weights, L, set_w = payload
                for t in [t for t in hold if t not in weights]:
                    adjust(t, 0.0)
                old = applied_level
                for t in [t for t in weights if t in hold]:
                    if set_w:
                        adjust(t, weights[t] * L * V)
                    elif old > 0 and L != old:
                        adjust(t, hold[t] * last[t] * L / old)
                for t in [t for t in weights if t not in hold]:
                    adjust(t, weights[t] * L * V)
                applied_level = L
            elif kind == "scale":
                factor, L = payload
                for t in list(hold):
                    adjust(t, hold[t] * last[t] * factor)
                applied_level = L
            elif kind == "sell":
                for t in payload:
                    if t in hold:
                        adjust(t, 0.0)
        if k + 1 < len(days) or decide_last:  # decide_last: rencana untuk hari bursa berikutnya (forward test)
            # tingkat eksposur yang diinginkan
            if not trend[k]:
                want_level = 0.0
            elif "A" in flags and not above50[k]:
                want_level = 0.5
            else:
                want_level = 1.0
            if month_end[k]:
                if want_level == 0:
                    base_w = {}
                else:
                    ok = P["elig"].loc[d] & (P["liq"].loc[d] >= liq_min) & cl.iloc[k].notna()
                    cand = P["mom"].loc[d][ok].dropna()
                    if rng is None:
                        pick = sorted(cand.index, key=lambda t: (-cand[t], t))[:N]
                    else:
                        pick = list(rng.choice(cand.index.to_numpy(), size=min(N, len(cand)), replace=False)) if len(cand) else []
                    if "C" in flags and pick:
                        iv = {t: 1 / P["vol60"].at[d, t] for t in pick if pd.notna(P["vol60"].at[d, t]) and P["vol60"].at[d, t] > 0}
                        tot = sum(iv.values()) or 1
                        base_w = {t: min(0.2, v / tot * (len(iv) / N)) for t, v in iv.items()}
                    else:
                        base_w = {t: 1 / N for t in pick}
                level = want_level
                pending = ("rebal", (dict(base_w), level, "C" in flags))
            else:
                if level == 0:
                    pass  # dari 0% hanya masuk di akhir bulan
                elif want_level != level:
                    if want_level == 0:
                        base_w = {}
                        pending = ("rebal", ({}, 0.0, False))
                    else:
                        pending = ("scale", (want_level / level, want_level))
                    level = want_level
                elif "D" in flags and base_w:
                    broken = [t for t in base_w if t in hold and pd.notna(P["sma50"].at[d, t]) and cl.iat[k, cl.columns.get_loc(t)] < P["sma50"].at[d, t]]
                    if broken:
                        for t in broken:
                            del base_w[t]
                        pending = ("sell", broken)
        eq.append(cash + sum(s * last[t] for t, s in hold.items()))
    if return_state:  # dipakai paper forward test: ekuitas mark-to-market (tanpa likuidasi) + isi portofolio
        state = {"cash": cash, "events": events,
                 "hold": {t: {"shares": s, "price": last[t], "value": s * last[t],
                              "entry_date": basis.get(t, {}).get("entry_date"),
                              "avg_entry_price": (basis[t]["cost"] / basis[t]["shares"]) if t in basis and basis[t]["shares"] else None}
                          for t, s in hold.items()},
                 "level_decided": level, "level_applied": applied_level, "pending": pending, "base_weights": base_w,
                 "trend_on": bool(trend[-1]), "ihsg_above_ma50": bool(above50[-1]), "last_date": str(days[-1].date())}
        return pd.Series(eq, index=days), state
    final = cash + sum(s * last[t] * (1 - FEE) for t, s in hold.items())
    s = pd.Series(eq, index=days)
    s.iloc[-1] = final
    return s


def main():
    mkt = add_market_indicators(load_ihsg()).set_index("date")
    mkt_df = add_market_indicators(load_ihsg())
    cache, out = {}, {}
    for name, (s, e, kind, lq) in PERIODS.items():
        if kind not in cache:
            cache[kind] = panels(load_universe(kind))
        P = cache[kind]
        res = {}
        for v, fl in VARIANTS.items():
            res[v] = stats(simulate(P, mkt, s, e, lq, fl))
        bh, _ = ihsg_curves(s, e, mkt_df)
        res["IHSG"] = stats(bh)
        out[name] = res
        print(f"\n=== {name} ===")
        for v, r in res.items():
            print(f"  {v:5s} Rp18jt->Rp{r['final']/1e6:6.1f}jt CAGR {r['cagr']*100:5.1f}% maxDD {r['max_dd']*100:6.1f}% Calmar {r['calmar']:.2f}", flush=True)
    p1 = out["P1_2004_2012"]
    chosen = max(["A", "C", "D", "ALL"], key=lambda v: p1[v]["calmar"])
    print("\nTERPILIH dari P1:", chosen)
    verdict_parts = {}
    for name in ["P2_2013_2020", "P3_2021_2026"]:
        s, e, kind, lq = PERIODS[name]
        P = cache[kind]
        rc = np.array([stats(simulate(P, mkt, s, e, lq, VARIANTS[chosen], rng=np.random.default_rng(SEED + i)))["cagr"] for i in range(N_RANDOM)])
        r, b, ih = out[name][chosen], out[name]["BASE"], out[name]["IHSG"]
        g = {"G1_cagr_gt_ihsg": r["cagr"] > ih["cagr"], "G2_calmar_gt_ihsg": r["calmar"] > ih["calmar"],
             "G3_dd_ge_-35": r["max_dd"] >= -0.35, "G4_ge_random_p75": r["cagr"] >= np.percentile(rc, 75),
             "G6_dd_better_than_base": r["max_dd"] > b["max_dd"]}
        out[name]["random"] = {"p25": float(np.percentile(rc, 25)), "median": float(np.median(rc)), "p75": float(np.percentile(rc, 75)),
                               "chosen_percentile": float((rc < r["cagr"]).mean() * 100)}
        out[name]["gates"] = g
        verdict_parts[name] = g
        print(name, "random:", {k: round(v * 100, 1) if k != "chosen_percentile" else round(v) for k, v in out[name]["random"].items()}, "gates:", g)
    out["chosen"] = chosen
    (OUT / "r7_summary.json").write_text(json.dumps(out, indent=2, default=str))


if __name__ == "__main__":
    main()
