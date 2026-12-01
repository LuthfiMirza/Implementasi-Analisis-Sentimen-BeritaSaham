#!/usr/bin/env python3
"""Riset SL/TP grid (1 Des 2026) — uji kombinasi stop loss, target profit, dan batas lama pegang
pada 3 aturan masuk (GABUNGAN, MOMENTUM, ACAK) di saham likuid IDX.

Metodologi (dikunci sebelum dijalankan, lihat reports/research_sltp_grid_20261201.md):
- Universe: semua ticker `stock_prices` (yahoo_history_incremental + price_adjustments.json dari
  R1-B) yang rata-rata nilai transaksi 20 hari SEBELUM hari sinyal >= Rp30 miliar (point-in-time).
- Entry: close hari bursa t+1 setelah sinyal hari t.
  - GABUNGAN: ret_2d <= -5% ATAU dd_20d <= -20% (semua ticker, kedua leg).
  - MOMENTUM: RSI14 Wilder > 60 (warm-up 150 hari).
  - ACAK: hari acak di ticker & tahun yang sama, jumlah 3x sinyal GABUNGAN, seed 20261201.
  - Cooldown 10 hari bursa per ticker per aturan (set trade sama untuk semua kombinasi exit).
- Exit harian (konservatif), mulai hari bursa setelah hari entry, sampai H hari:
  open<=SL -> keluar di open; open>=TP -> keluar di open; low<=SL -> SL; high>=TP -> TP
  (kalau SL & TP kena di hari yang sama, dianggap SL dulu); hari ke-H -> close.
- Biaya 0,8% round-trip.
- Grid: SL {1,2,3,4}% x TP {2,3,4,5}% x H {1,3,5,10} hari = 64 kombinasi.
- Periode: A 2021-09-02..2023-12-29 (PILIH), B 2024-01-02..2025-11-28 (CEK 1),
  C 2025-12-01..2026-11-20 (CEK 2). Kombinasi terbaik dipilih HANYA dari A (rata-rata net/trade,
  n >= 100), lalu dinilai apa adanya di B dan C.
"""
from __future__ import annotations

import sys
from itertools import product
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / "research_r1"))
import load_data as L  # noqa: E402

import os  # noqa: E402

# Varian sensitivitas lewat env: SLTP_FEE (default 0.008), SLTP_TIE=tp (target dianggap kena duluan
# kalau SL & TP sama-sama tersentuh di satu hari — versi OPTIMIS), SLTP_TAG (sufiks folder output).
FEE = float(os.environ.get("SLTP_FEE", "0.008"))
TIE_TP_FIRST = os.environ.get("SLTP_TIE", "sl") == "tp"
OUT = HERE.parents[1] / "output" / "research_sltp" / os.environ.get("SLTP_TAG", "main")
SLS = [0.01, 0.02, 0.03, 0.04]
TPS = [0.02, 0.03, 0.04, 0.05]
HOLDS = [1, 3, 5, 10]
MIN_TURNOVER = 30e9
COOLDOWN = 10
SEED = 20261201
PERIODS = {
    "A_2021_2023": ("2021-09-02", "2023-12-29"),
    "B_2024_2025": ("2024-01-02", "2025-11-28"),
    "C_2025_2026": ("2025-12-01", "2026-11-20"),
}


def rsi_wilder(close: pd.Series, period: int = 14) -> pd.Series:
    delta = close.diff()
    gain = delta.clip(lower=0).ewm(alpha=1 / period, adjust=False).mean()
    loss = (-delta.clip(upper=0)).ewm(alpha=1 / period, adjust=False).mean()
    rs = gain / loss.replace(0, np.nan)
    return 100 - (100 / (1 + rs))


def prepare() -> dict[str, pd.DataFrame]:
    px = L.load_prices(adjusted=True)
    px["date"] = pd.to_datetime(px["date"])
    out = {}
    for t, g in px.groupby("ticker"):
        g = g.sort_values("date").reset_index(drop=True)
        if len(g) < 60:
            continue
        g["ret_2d"] = g["close"].pct_change(2)
        g["dd_20d"] = g["close"] / g["close"].rolling(20).max() - 1
        g["rsi"] = rsi_wilder(g["close"])
        g["turn20"] = (g["close"] * g["volume"]).rolling(20).mean().shift(1)
        g["idx"] = np.arange(len(g))
        out[t] = g
    return out


def apply_cooldown(idxs: list[int]) -> list[int]:
    kept, last = [], -10**9
    for i in sorted(idxs):
        if i - last > COOLDOWN:
            kept.append(i)
            last = i
    return kept


def signals(data: dict[str, pd.DataFrame]) -> pd.DataFrame:
    rng = np.random.default_rng(SEED)
    rows = []
    for t, g in data.items():
        liquid = (g["turn20"] >= MIN_TURNOVER) & (g["idx"] >= 20) & (g["idx"] < len(g) - 1)
        gab = g.index[liquid & ((g["ret_2d"] <= -0.05) | (g["dd_20d"] <= -0.20))].tolist()
        mom = g.index[liquid & (g["idx"] >= 150) & (g["rsi"] > 60)].tolist()
        gab_k = apply_cooldown(gab)
        for name, idxs in (("GABUNGAN", gab_k), ("MOMENTUM", apply_cooldown(mom))):
            rows += [(name, t, i) for i in idxs]
        # ACAK: per tahun, 3x jumlah sinyal GABUNGAN (min 3), dari hari likuid tahun itu
        pool = g[liquid]
        years = g.loc[gab_k, "date"].dt.year.value_counts().to_dict()
        for y in pool["date"].dt.year.unique():
            cand = pool.index[pool["date"].dt.year == y].to_numpy()
            k = min(len(cand), max(3, 3 * years.get(y, 0)))
            if k == 0:
                continue
            pick = rng.choice(cand, size=k, replace=False).tolist()
            rows += [("ACAK", t, i) for i in apply_cooldown(pick)]
    return pd.DataFrame(rows, columns=["rule", "ticker", "sig_i"])


def simulate(data, sig: pd.DataFrame) -> pd.DataFrame:
    recs = []
    combos = list(product(SLS, TPS, HOLDS))
    for r in sig.itertuples(index=False):
        g = data[r.ticker]
        e = r.sig_i + 1  # entry di close t+1
        entry = g.at[e, "close"]
        if not np.isfinite(entry) or entry <= 0:
            continue
        fut = g.iloc[e + 1 : e + 1 + max(HOLDS)]
        if len(fut) < max(HOLDS):
            continue
        o, h, lo, c = (fut[k].to_numpy() / entry for k in ("open", "high", "low", "close"))
        for sl, tp, hold in combos:
            ex = None
            for j in range(hold):
                if o[j] <= 1 - sl:
                    ex = o[j]
                elif o[j] >= 1 + tp:
                    ex = o[j]
                elif TIE_TP_FIRST and h[j] >= 1 + tp:
                    ex = 1 + tp
                elif lo[j] <= 1 - sl:
                    ex = 1 - sl
                elif h[j] >= 1 + tp:
                    ex = 1 + tp
                if ex is not None:
                    break
            if ex is None:
                ex = c[hold - 1]
            recs.append((r.rule, r.ticker, g.at[e, "date"], sl, tp, hold, ex - 1 - FEE))
    return pd.DataFrame(recs, columns=["rule", "ticker", "entry_date", "sl", "tp", "hold", "net"])


def summarize(df: pd.DataFrame) -> pd.DataFrame:
    def agg(x: pd.DataFrame) -> pd.Series:
        n = len(x)
        win = x["net"][x["net"] > 0].sum()
        loss = -x["net"][x["net"] < 0].sum()
        month = x.groupby(x["entry_date"].dt.to_period("M"))["net"].sum()
        return pd.Series({
            "n": n,
            "wr": (x["net"] > 0).mean() * 100,
            "avg_net": x["net"].mean() * 100,
            "pf": win / loss if loss > 0 else np.nan,
            "bulan_positif_pct": (month > 0).mean() * 100,
        })
    return df.groupby(["rule", "period", "sl", "tp", "hold"]).apply(agg, include_groups=False).reset_index()


def main() -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    data = prepare()
    sig = signals(data)
    trades = simulate(data, sig)
    trades["period"] = None
    for p, (a, b) in PERIODS.items():
        m = (trades["entry_date"] >= a) & (trades["entry_date"] <= b)
        trades.loc[m, "period"] = p
    trades = trades.dropna(subset=["period"])
    summ = summarize(trades)
    summ.to_csv(OUT / "grid_summary.csv", index=False)
    print("Universe ticker yang pernah likuid:", trades["ticker"].nunique())
    print(trades.groupby(["rule", "period"])["ticker"].size().div(len(SLS) * len(TPS) * len(HOLDS)).astype(int).unstack())

    pick_rows = []
    for rule in ["GABUNGAN", "MOMENTUM", "ACAK"]:
        s = summ[summ["rule"] == rule]
        a = s[(s["period"] == "A_2021_2023") & (s["n"] >= 100)].sort_values("avg_net", ascending=False)
        if a.empty:
            continue
        best = a.iloc[0]
        key = (best.sl, best.tp, best.hold)
        for p in PERIODS:
            row = s[(s["period"] == p) & (s["sl"] == key[0]) & (s["tp"] == key[1]) & (s["hold"] == key[2])]
            if not row.empty:
                pick_rows.append({"rule": rule, "dipilih_dari_A": f"SL{key[0]*100:.0f}/TP{key[1]*100:.0f}/H{key[2]}", "period": p, **row.iloc[0][["n", "wr", "avg_net", "pf", "bulan_positif_pct"]].to_dict()})
        # stabilitas peringkat 64 kombinasi antara A dan B
        pa = s[s["period"] == "A_2021_2023"].set_index(["sl", "tp", "hold"])["avg_net"]
        pb = s[s["period"] == "B_2024_2025"].set_index(["sl", "tp", "hold"])["avg_net"]
        pc = s[s["period"] == "C_2025_2026"].set_index(["sl", "tp", "hold"])["avg_net"]
        print(f"{rule}: korelasi peringkat A vs B = {pa.rank().corr(pb.rank()):.2f}, A vs C = {pa.rank().corr(pc.rank()):.2f}; "
              f"kombinasi positif A/B/C = {(pa > 0).sum()}/{(pb > 0).sum()}/{(pc > 0).sum()} dari 64")
    picks = pd.DataFrame(pick_rows)
    picks.to_csv(OUT / "picked_from_A.csv", index=False)
    print("\n== Kombinasi terbaik dipilih dari A, dinilai di B & C ==")
    print(picks.round(2).to_string(index=False))

    print("\n== Fokus target 3% (semua SL & hold), rata-rata net/trade % ==")
    tp3 = summ[summ["tp"] == 0.03].pivot_table(index=["rule", "sl", "hold"], columns="period", values="avg_net").round(2)
    tp3.to_csv(OUT / "tp3_table.csv")
    print(tp3.to_string())


if __name__ == "__main__":
    main()
