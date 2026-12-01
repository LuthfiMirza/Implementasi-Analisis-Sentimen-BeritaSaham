#!/usr/bin/env python3
"""Riset "tanpa stop loss, tunggu sampai +3%" (1 Des 2026).

Ide user: kalau harga turun gapapa, yang penting target +3% tercapai, rutin & konsisten.
Uji: masuk di close t+1 (aturan masuk GABUNGAN / MOMENTUM / ACAK, sama dengan run_sltp.py), keluar
begitu HIGH menyentuh entry x (1 + TP) (atau di open kalau dibuka di atas target); kalau belum
kena sampai batas waktu H hari bursa, keluar di close hari ke-H (atau tetap dipegang = "nyangkut").
Tanpa stop loss. Biaya 0,8%.

Yang diukur, selain win rate & rata-rata: rugi terburuk, berapa lama uang tertahan, dan
return per hari modal terpakai — karena strategi tanpa SL bisa "selalu menang" tapi menyandera
modal berbulan-bulan.

Per saham: dipilih di 2021–2023 (A), dicek di 2024–2025 (B) & 2025–2026 (C).
"""
from __future__ import annotations

import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import run_sltp as R  # noqa: E402

OUT = HERE.parents[1] / "output" / "research_sltp" / "tp_nosl"
FEE = 0.008
TPS = [0.02, 0.03, 0.05]
HOLDS = [5, 20, 60, 250]


def simulate(data, sig):
    recs = []
    for r in sig.itertuples(index=False):
        g = data[r.ticker]
        e = r.sig_i + 1
        entry = g.at[e, "close"]
        fut = g.iloc[e + 1 : e + 1 + max(HOLDS)]
        if len(fut) < min(HOLDS) or not np.isfinite(entry) or entry <= 0:
            continue
        o, h, lo, c = (fut[k].to_numpy() / entry for k in ("open", "high", "low", "close"))
        for tp in TPS:
            hit = np.where(h >= 1 + tp)[0]
            first = int(hit[0]) if len(hit) else None
            for hold in HOLDS:
                if hold > len(fut):
                    continue  # data ke depan belum cukup untuk batas waktu ini
                if first is not None and first < hold:
                    j = first
                    ex = max(o[j], 1 + tp) if o[j] >= 1 + tp else 1 + tp
                    days = j + 1
                    hit_flag = True
                else:
                    j = hold - 1
                    ex = c[j]
                    days = hold
                    hit_flag = False
                worst = lo[: j + 1].min() - 1  # penurunan terdalam selama dipegang
                recs.append((r.rule, r.ticker, g.at[e, "date"], tp, hold, ex - 1 - FEE, days, hit_flag, worst))
    return pd.DataFrame(recs, columns=["rule", "ticker", "entry_date", "tp", "hold", "net", "days", "hit", "worst_dd"])


def period_of(d):
    for p, (a, b) in R.PERIODS.items():
        if pd.Timestamp(a) <= d <= pd.Timestamp(b):
            return p
    return None


def main():
    OUT.mkdir(parents=True, exist_ok=True)
    data = R.prepare()
    sig = R.signals(data)
    t = simulate(data, sig)
    t["period"] = t["entry_date"].map(period_of)
    t = t.dropna(subset=["period"])
    t.to_csv(OUT / "trades.csv.gz", index=False, compression="gzip")

    def agg(x):
        return pd.Series({
            "n": len(x),
            "kena_target_pct": x["hit"].mean() * 100,
            "wr": (x["net"] > 0).mean() * 100,
            "avg_net": x["net"].mean() * 100,
            "rugi_terburuk": x["net"].min() * 100,
            "p5_net": x["net"].quantile(0.05) * 100,
            "rata_hari_pegang": x["days"].mean(),
            "net_per_hari_bp": x["net"].sum() / x["days"].sum() * 1e4,
            "turun_dalam_saat_pegang_median": x["worst_dd"].median() * 100,
        })

    s = t.groupby(["rule", "tp", "hold", "period"]).apply(agg, include_groups=False).reset_index()
    s.to_csv(OUT / "summary.csv", index=False)
    pd.set_option("display.width", 220)
    print("== Target 3%, tanpa SL ==")
    print(s[s.tp == 0.03].round(2).to_string(index=False))

    # Per saham: pilih di A (target 3%, hold 20), cek di B & C. Minimal 15 trade di A.
    x = t[(t.tp == 0.03) & (t.hold == 20) & (t.rule == "ACAK")]
    per = x.groupby(["ticker", "period"])["net"].agg(["size", "mean"]).unstack("period")
    per.columns = [f"{a}_{b}" for a, b in per.columns]
    per = per[per.get("size_A_2021_2023", 0) >= 15].sort_values("mean_A_2021_2023", ascending=False)
    per.to_csv(OUT / "per_ticker_acak_tp3_h20.csv")
    print("\n== Per saham (masuk ACAK, TP3%, maks 20 hari) — 10 teratas di A, lalu nilai di B & C ==")
    cols = [c for c in per.columns if c.startswith("mean_")]
    print((per[cols] * 100).round(2).head(10).to_string())
    top = per.head(10).index
    for p in ["A_2021_2023", "B_2024_2025", "C_2025_2026"]:
        col = f"mean_{p}"
        if col in per:
            print(f"  rata-rata 10 saham teratas-A di {p}: {per.loc[top, col].mean()*100:+.2f}% | semua saham: {per[col].mean()*100:+.2f}%")
    print("  korelasi peringkat saham A vs B:", round(per["mean_A_2021_2023"].rank().corr(per["mean_B_2024_2025"].rank()), 2),
          "| A vs C:", round(per["mean_A_2021_2023"].rank().corr(per["mean_C_2025_2026"].rank()), 2))
    for tk in ["BUMI", "DEWA"]:
        if tk in per.index:
            print(f"  {tk}:", {c: round(per.loc[tk, c] * 100, 2) for c in cols})

    # Pembanding: beli-diamkan 20 & 60 hari di hari acak yang sama
    bh = t[(t.rule == "ACAK") & (t.tp == 0.05)]
    print("\n== Pembanding: dari entry acak yang sama ==")
    for hold in [20, 60]:
        z = t[(t.rule == "ACAK") & (t.tp == 0.03) & (t.hold == hold)]
        print(f"  TP3 tanpa SL maks {hold} hari: avg {z.net.mean()*100:+.2f}%  per hari {z.net.sum()/z.days.sum()*1e4:+.1f} bp")


if __name__ == "__main__":
    main()
