#!/usr/bin/env python3
"""R5 Part C: analisis aliran asing EKSPLORATIF; tidak pernah membuat aturan trading.

Perbaikan (1 Des 2026) dari versi pertama:
- filter likuiditas point-in-time: rata-rata nilai transaksi 20 hari SEBELUM hari t >= Rp30 miliar
  (versi awal memakai nilai hari t itu sendiri, dan memfilter sebelum rolling 5 hari);
- return ke depan diukur dari close t+1 (data asing hari t baru terbit setelah bursa tutup);
- harga memakai loader R1-B (price_adjustments.json diterapkan).
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd
import pymysql

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "output" / "research_r5"
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))


def conn():
    return pymysql.connect(host="127.0.0.1", port=3306, user="root", password="", database="sentimena_dashboard",
                           cursorclass=pymysql.cursors.DictCursor)


def load_flow() -> pd.DataFrame:
    with conn() as db, db.cursor() as cur:
        cur.execute("""SELECT trade_date date, stock_code ticker, value, foreign_net_value
                       FROM idx_daily_summaries WHERE source='idx_scrape' ORDER BY stock_code, trade_date""")
        df = pd.DataFrame(cur.fetchall())
    df["date"] = pd.to_datetime(df["date"])
    for c in ["value", "foreign_net_value"]:
        df[c] = pd.to_numeric(df[c], errors="coerce")
    return df.dropna()


def run() -> dict:
    import load_data as L

    OUT.mkdir(parents=True, exist_ok=True)
    flow = load_flow().sort_values(["ticker", "date"])
    g = flow.groupby("ticker")
    flow["liq20"] = g["value"].transform(lambda s: s.shift(1).rolling(20, min_periods=20).mean())
    flow["net5"] = g["foreign_net_value"].transform(lambda s: s.rolling(5, min_periods=5).sum())
    pos = flow["foreign_net_value"] > 0
    flow["buy_streak"] = pos.groupby([flow["ticker"], (pos != pos.groupby(flow["ticker"]).shift()).cumsum()]).cumcount() + 1
    flow.loc[~pos, "buy_streak"] = 0

    px = L.load_prices(adjusted=True)[["ticker", "date", "close"]]
    px["date"] = pd.to_datetime(px["date"])
    px = px.sort_values(["ticker", "date"])
    c = px.groupby("ticker")["close"]
    px["entry_next"] = c.shift(-1)                      # close t+1 (paling cepat bisa beli)
    px["fwd5"] = c.shift(-6) / px["entry_next"] - 1     # close t+1 -> t+6
    px["fwd20"] = c.shift(-21) / px["entry_next"] - 1   # close t+1 -> t+21
    px["prior5"] = px["close"] / c.shift(5) - 1         # t-5 -> t (apakah asing ikut harga?)

    j = flow.merge(px, on=["ticker", "date"], how="inner")
    j = j[(j["liq20"] >= 30e9) & j["net5"].notna()]
    j["flow_q"] = j.groupby("date")["net5"].transform(
        lambda s: pd.qcut(s.rank(method="first"), 5, labels=False) + 1 if len(s) >= 10 else np.nan)
    j = j.dropna(subset=["flow_q"])
    q = j.groupby("flow_q").agg(
        observasi=("ticker", "size"), saham=("ticker", "nunique"), median_net5_miliar=("net5", lambda s: s.median() / 1e9),
        prior5_mean=("prior5", "mean"), fwd5_mean=("fwd5", "mean"), fwd5_median=("fwd5", "median"),
        fwd20_mean=("fwd20", "mean"), fwd20_median=("fwd20", "median"), fwd5_win=("fwd5", lambda s: (s > 0.008).mean()),
    ).reset_index()
    q["fwd5_net"] = q["fwd5_mean"] - 0.008
    q["fwd20_net"] = q["fwd20_mean"] - 0.008
    q.to_csv(OUT / "part_c_flow_quintiles.csv", index=False)

    # streak beli asing
    j["streak_band"] = pd.cut(j["buy_streak"], [-1, 0, 2, 4, 100], labels=["jual (0)", "1-2 hari", "3-4 hari", ">=5 hari"])
    st = j.groupby("streak_band", observed=True).agg(observasi=("ticker", "size"), prior5=("prior5", "mean"),
                                                     fwd5=("fwd5", "mean"), fwd20=("fwd20", "mean")).reset_index()
    st.to_csv(OUT / "part_c_streak.csv", index=False)

    # kelengkapan data: tanggal bursa IHSG yang tidak ada di idx_scrape
    from trend_market import load_ihsg
    ih = load_ihsg()
    span = ih[(ih.date >= flow.date.min()) & (ih.date <= flow.date.max())].date
    missing = sorted(set(span.dt.date) - set(flow.date.dt.date))
    with conn() as db, db.cursor() as cur:
        cur.execute("SELECT COUNT(*) n, COUNT(DISTINCT snapshot_date) snapshots, MIN(snapshot_date) d0, MAX(snapshot_date) d1, "
                    "GROUP_CONCAT(DISTINCT source) src FROM ksei_ownerships")
        ksei = cur.fetchone()
    payload = {
        "flow_days": int(flow.date.nunique()), "flow_start": str(flow.date.min().date()), "flow_end": str(flow.date.max().date()),
        "observasi_likuid": int(len(j)), "saham_likuid": int(j.ticker.nunique()),
        "tanggal_bursa_bolong": [str(d) for d in missing],
        "ksei": {k: str(v) for k, v in ksei.items()},
        "quintiles": json.loads(q.to_json(orient="records")),
        "streak": json.loads(st.to_json(orient="records")),
        "hypothesis_forward_locked": (
            "Mulai 1 Des 2026: di antara saham yang memenuhi sinyal masuk tren Bagian B (dengan filter pasar), "
            "trade yang pada hari sinyal punya foreign_net_value kumulatif 5 hari > 0 akan dibandingkan dengan "
            "trade yang <= 0. Dinilai setelah minimal 40 trade per kelompok, metrik rata-rata net per trade "
            "(biaya 0,8%) dan PF; hipotesis didukung bila kelompok asing-beli unggul >= 1 pp dengan CI95 bawah > 0."),
        "broker_summary": ("Tidak ada data broker-per-saham-per-hari di proyek. Pilihan: ekspor manual dari platform "
                           "yang syarat layanannya mengizinkan, atau vendor berbayar. Jangan scraping platform yang melarangnya."),
    }
    (OUT / "part_c_summary.json").write_text(json.dumps(payload, indent=2, default=str), encoding="utf-8")
    return payload


if __name__ == "__main__":
    p = run()
    print("hari data:", p["flow_days"], p["flow_start"], "->", p["flow_end"], "| observasi likuid:", p["observasi_likuid"],
          "saham:", p["saham_likuid"])
    print("tanggal bursa bolong:", p["tanggal_bursa_bolong"])
    print("KSEI:", p["ksei"])
    print(pd.DataFrame(p["quintiles"]).round(4).to_string(index=False))
    print(pd.DataFrame(p["streak"]).round(4).to_string(index=False))
