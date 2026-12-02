"""
FNB1 — uji sinyal net buy asing. Implementasi persis docs/research/FOREIGN_NET_BUY_PROTOCOL.md
(dikunci 3 Des 2026 sebelum hasil dilihat). Jangan ubah parameter utama; varian hanya sensitivitas.

Jalankan: python3 quant/research_fnb1_foreign_net_buy.py  ->  output/research/fnb1/result.json
"""

from __future__ import annotations

import json
import math
from pathlib import Path

import numpy as np
import pandas as pd
import pymysql

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "output" / "research" / "fnb1"
COST = 0.008
SEED = 20261203
REPS = 1000
MAIN = {"hold": 10, "window": 5, "quantile": 0.10, "min_value": 10e9}
MIN_PRICE = 100
LIQ_DAYS = 20


def load() -> dict[str, pd.DataFrame]:
    conn = pymysql.connect(host="127.0.0.1", user="root", password="", database="sentimena_dashboard", port=3306)
    try:
        cur = conn.cursor()
        cur.execute("select trade_date, stock_code, previous, close, value, foreign_net_value from idx_daily_summaries")
        df = pd.DataFrame(cur.fetchall(), columns=["date", "code", "previous", "close", "value", "fnv"])
    finally:
        conn.close()
    for c in ["previous", "close", "value", "fnv"]:
        df[c] = df[c].astype(float)
    return {c: df.pivot(index="date", columns="code", values=c).sort_index() for c in ["previous", "close", "value", "fnv"]}


def prepare(w: dict[str, pd.DataFrame]) -> dict:
    close, prev = w["close"], w["previous"]
    present = close.notna()
    ret = (close / prev - 1).where((close > 0) & (prev > 0), 0.0).fillna(0.0)  # hari tanpa data / suspensi = 0
    return {"close": close, "present": present, "ret": ret, "value": w["value"].fillna(0.0), "fnv": w["fnv"].fillna(0.0),
            "prior_rows": present.cumsum().shift(1).fillna(0)}


def run(d: dict, hold: int, window: int, quantile: float, min_value: float) -> dict:
    dates = d["ret"].index
    n = len(dates)
    liq = d["value"].rolling(LIQ_DAYS).mean()
    sum_v = d["value"].rolling(window).sum()
    score = d["fnv"].rolling(window).sum() / sum_v.where(sum_v > 0)
    growth = (1 + d["ret"]).cumprod()
    days = []
    for t in range(LIQ_DAYS, n - 1 - hold):
        uni = (d["present"].iloc[t] & (d["prior_rows"].iloc[t] >= LIQ_DAYS) & (liq.iloc[t] >= min_value)
               & (d["close"].iloc[t] >= MIN_PRICE) & (d["value"].iloc[t] > 0) & score.iloc[t].notna())
        codes = uni[uni].index
        if len(codes) < 10:
            continue
        entry, exit_ = t + 1, t + 1 + hold
        net = (growth.iloc[exit_][codes] / growth.iloc[entry][codes] - 1) - COST
        ranked = score.iloc[t][codes].sort_values(kind="mergesort")
        k = max(1, math.ceil(quantile * len(codes)))
        days.append({
            "t": t, "date": str(dates[t]), "k": k, "n_universe": len(codes),
            "universe": net.values.astype(float),
            "top": net[ranked.index[-k:]].values.astype(float),
            "bottom": net[ranked.index[:k]].values.astype(float),
            "top_codes": list(ranked.index[-k:]),
            "top_unbuyable": int((d["value"].iloc[entry][ranked.index[-k:]] <= 0).sum()),
        })
    return summarize(days)


def summarize(days: list[dict]) -> dict:
    top = np.concatenate([x["top"] for x in days])
    bottom = np.concatenate([x["bottom"] for x in days])
    weights = np.array([x["k"] for x in days], float)
    uni_day = np.array([x["universe"].mean() for x in days])
    uni = float((uni_day * weights).sum() / weights.sum())  # dibobot jumlah pilihan per hari
    top_day = np.array([x["top"].mean() for x in days])

    rng = np.random.default_rng(SEED)
    rand = np.empty(REPS)
    for r in range(REPS):
        total = sum(x["universe"][rng.choice(x["n_universe"], x["k"], replace=False)].sum() for x in days)
        rand[r] = total / weights.sum()

    thirds = []
    for part in np.array_split(np.arange(len(days)), 3):
        ex = float(sum((days[i]["top"] - days[i]["universe"].mean()).sum() for i in part) / weights[part].sum())
        thirds.append({"dari": days[part[0]]["date"], "sampai": days[part[-1]]["date"], "excess": ex,
                       "top": float(np.concatenate([days[i]["top"] for i in part]).mean())})

    cohorts = np.array([x["top"].mean() - x["universe"].mean() for x in days if (x["t"] - days[0]["t"]) % 10 == 0])
    tstat = float(cohorts.mean() / (cohorts.std(ddof=1) / math.sqrt(len(cohorts)))) if len(cohorts) > 1 else None

    trimmed = np.sort(top)[:-3]
    mean = float(top.mean())
    checks = {
        "F1_net_positif": mean > 0,
        "F2_di_atas_universe": mean > uni,
        "F3_di_atas_p95_acak": mean > float(np.percentile(rand, 95)),
        "F4_2_dari_3_subperiode": sum(p["excess"] > 0 for p in thirds) >= 2,
        "F5_di_atas_asing_jual": mean > float(bottom.mean()),
        "F6_tanpa_3_terbaik": float(trimmed.mean()) > uni,
    }
    return {
        "hari_sinyal": len(days), "dari": days[0]["date"], "sampai": days[-1]["date"],
        "trade": int(len(top)), "universe_rata_saham": float(np.mean([x["n_universe"] for x in days])),
        "tak_bisa_dibeli_t1": int(sum(x["top_unbuyable"] for x in days)),
        "top_mean": mean, "top_median": float(np.median(top)), "top_win": float((top > 0).mean()),
        "universe_ew": uni, "universe_ew_per_hari": float(uni_day.mean()), "top_mean_per_hari": float(top_day.mean()),
        "excess": mean - uni, "bottom_mean": float(bottom.mean()),
        "acak_mean": float(rand.mean()), "acak_p95": float(np.percentile(rand, 95)),
        "persentil_vs_acak": float((rand < mean).mean() * 100),
        "top_mean_tanpa_3_terbaik": float(trimmed.mean()),
        "subperiode": thirds, "kohort_non_overlap": int(len(cohorts)), "kohort_excess_mean": float(cohorts.mean()),
        "kohort_tstat": tstat, "checks": checks, "lolos": all(checks.values()),
    }


def main() -> None:
    w = load()
    d = prepare(w)
    raw = (w["close"] / w["previous"] - 1).where((w["close"] > 0) & (w["previous"] > 0))
    quality = {"hari": len(raw), "saham": raw.shape[1], "baris_per_hari_min": int(d["present"].sum(axis=1).min()),
               "baris_per_hari_max": int(d["present"].sum(axis=1).max()),
               "return_harian_di_atas_36pct": int((raw > 0.36).sum().sum()),
               "return_harian_di_bawah_minus36pct": int((raw < -0.36).sum().sum())}
    result = {"data": quality, "utama": run(d, **MAIN), "sensitivitas": {}}
    variants = {"hold_5": {"hold": 5}, "hold_20": {"hold": 20}, "window_1": {"window": 1}, "window_10": {"window": 10},
                "kuintil": {"quantile": 0.20}, "likuiditas_30M": {"min_value": 30e9}}
    for name, override in variants.items():
        result["sensitivitas"][name] = run(d, **{**MAIN, **override})
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / "result.json").write_text(json.dumps(result, indent=2, default=bool))

    print("DATA", quality)
    u = result["utama"]
    for k, v in u.items():
        if k not in ("subperiode", "checks"):
            print(f"{k:26s} {v}")
    for p in u["subperiode"]:
        print("sub", p)
    print(u["checks"])
    print("\nSENSITIVITAS (tidak mengubah keputusan)")
    for name, s in result["sensitivitas"].items():
        print(f"{name:15s} top {s['top_mean']:+.4f} uni {s['universe_ew']:+.4f} excess {s['excess']:+.4f} "
              f"bottom {s['bottom_mean']:+.4f} pct_acak {s['persentil_vs_acak']:.1f} lolos={s['lolos']}")


if __name__ == "__main__":
    main()
