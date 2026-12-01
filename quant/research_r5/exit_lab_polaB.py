#!/usr/bin/env python3
"""Lab strategi KELUAR untuk pola B "hijau kuat" (1 Des 2026).

DIKUNCI sebelum dijalankan (commit file ini dulu, baru hasil):
- Masuk: pola B persis seperti protokol forward (naik >= 5%, volume >= 1,1x rata-rata 20 hari sebelumnya,
  close >= MA20, likuid), jeda 5 hari bursa per saham, beli di close hari bursa BESOK. Biaya 0,8%.
- Semua strategi keluar dievaluasi pada set sinyal yang SAMA, keluar di close (tidak ada eksekusi
  intraday), batas pegang maksimal 40 hari bursa.
- PILIH di data lama (U-LONG 58 saham, 2004-2020, likuid >= Rp10 miliar). Kriteria pilih: rata-rata
  net per trade, dengan syarat median > 0 dan >= 100 trade. CEK di data baru (130 saham, 2021-09 ->
  2026-11, likuid >= Rp30 miliar) tanpa mengubah apa pun. Dilaporkan juga dengan & tanpa filter IHSG.

Daftar strategi keluar (tidak boleh ditambah setelah melihat hasil):
  X00 tahan tetap 20 hari (baseline protokol sekarang)
  X01 tahan tetap 10 hari          X02 tahan tetap 40 hari
  X03 trailing 5% dari close tertinggi    X04 trailing 8%    X05 trailing 12%
  X06 trailing 3xATR20 dari close tertinggi
  X07 close di bawah MA5           X08 close di bawah MA10
  X09 "jenuh beli lalu melemah": RSI14 pernah > 75 sejak masuk, lalu RSI turun < 70
  X10 Bollinger: pernah close di atas pita atas (MA20+2sd), lalu close kembali di bawah pita atas
  X11 "pembalikan": sudah untung >= 10%, lalu close di bawah low hari sebelumnya
  X12 target tetap +10%            X13 target tetap +15%
  X14 trailing 8% + stop loss -8%  X15 X09 + stop loss -8%
"""
from __future__ import annotations

import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from trend_market import load_ihsg  # noqa: E402
from trend_stocks import load_universe  # noqa: E402

FEE = 0.008
MAXH = 40
OUT = HERE.parents[1] / "output" / "research_r5"


def prep(df: pd.DataFrame) -> pd.DataFrame:
    g = df.sort_values("date").reset_index(drop=True).copy()
    c = g["close"]
    d = c.diff()
    gn = d.clip(lower=0).ewm(alpha=1 / 14, adjust=False).mean()
    ls = (-d.clip(upper=0)).ewm(alpha=1 / 14, adjust=False).mean()
    g["rsi"] = 100 - 100 / (1 + gn / ls)
    g["ma5"] = c.rolling(5).mean()
    g["ma10"] = c.rolling(10).mean()
    g["ma20"] = c.rolling(20).mean()
    g["bbu"] = g["ma20"] + 2 * c.rolling(20).std()
    g["ret"] = c.pct_change()
    g["volx"] = g["volume"] / g["volume"].shift(1).rolling(20).mean()
    g["liq"] = (c * g["volume"]).shift(1).rolling(20).mean()
    prev = c.shift(1)
    trr = pd.concat([g["high"] - g["low"], (g["high"] - prev).abs(), (g["low"] - prev).abs()], axis=1).max(axis=1)
    g["atr"] = trr.rolling(20).mean()
    return g


def exit_index(g: pd.DataFrame, e: int, rule: str) -> int:
    """Indeks bar keluar (keluar di close bar itu)."""
    c, lo = g["close"].to_numpy(), g["low"].to_numpy()
    ep = c[e]
    last = min(e + MAXH, len(g) - 1)
    peak = ep
    rsi_hot = False
    above_bb = False
    for j in range(e + 1, last + 1):
        peak = max(peak, c[j])
        r = c[j] / ep - 1
        if rule in ("X00", "X01", "X02"):
            if j - e >= {"X00": 20, "X01": 10, "X02": 40}[rule]:
                return j
            continue
        if rule in ("X14", "X15") and r <= -0.08:
            return j
        if rule == "X03" and c[j] <= peak * 0.95: return j
        if rule in ("X04", "X14") and c[j] <= peak * 0.92: return j
        if rule == "X05" and c[j] <= peak * 0.88: return j
        if rule == "X06" and pd.notna(g.at[j, "atr"]) and c[j] <= peak - 3 * g.at[j, "atr"]: return j
        if rule == "X07" and c[j] < g.at[j, "ma5"]: return j
        if rule == "X08" and c[j] < g.at[j, "ma10"]: return j
        if rule in ("X09", "X15"):
            if g.at[j, "rsi"] > 75: rsi_hot = True
            elif rsi_hot and g.at[j, "rsi"] < 70: return j
        if rule == "X10":
            if c[j] > g.at[j, "bbu"]: above_bb = True
            elif above_bb and c[j] < g.at[j, "bbu"]: return j
        if rule == "X11" and peak / ep - 1 >= 0.10 and c[j] < lo[j - 1]: return j
        if rule == "X12" and r >= 0.10: return j
        if rule == "X13" and r >= 0.15: return j
    return last


RULES = [f"X{i:02d}" for i in range(16)]
NAMES = {"X00": "tahan 20 hari (sekarang)", "X01": "tahan 10 hari", "X02": "tahan 40 hari", "X03": "trailing 5%",
         "X04": "trailing 8%", "X05": "trailing 12%", "X06": "trailing 3xATR", "X07": "close < MA5",
         "X08": "close < MA10", "X09": "RSI >75 lalu <70", "X10": "keluar pita atas Bollinger",
         "X11": "untung>=10% lalu tembus low kemarin", "X12": "target +10%", "X13": "target +15%",
         "X14": "trailing 8% + SL -8%", "X15": "RSI>75 lalu <70 + SL -8%"}


def run(kind: str, start: str, end: str, liq: float, trend: pd.Series) -> pd.DataFrame:
    rows = []
    for t, df in load_universe(kind).items():
        g = prep(df)
        m = ((g["date"] >= start) & (g["date"] <= end) & (g["liq"] >= liq) & (g.index >= 60)
             & (g["ret"] >= 0.05) & (g["volx"] >= 1.1) & (g["close"] >= g["ma20"])).to_numpy()
        last = -99
        for i in np.where(m)[0]:
            if i - last < 5 or i + 2 >= len(g):
                continue
            last = i
            e = i + 1
            on = bool(trend.asof(g.at[i, "date"]))
            for rule in RULES:
                x = exit_index(g, e, rule)
                rows.append((rule, t, g.at[i, "date"], on, g.at[x, "close"] / g.at[e, "close"] - 1 - FEE, x - e))
    return pd.DataFrame(rows, columns=["rule", "ticker", "date", "ihsg_on", "net", "hold"])


def summarize(r: pd.DataFrame) -> pd.DataFrame:
    def agg(x):
        w, l = x["net"][x["net"] > 0].sum(), -x["net"][x["net"] < 0].sum()
        return pd.Series({"n": len(x), "rata%": 100 * x["net"].mean(), "median%": 100 * x["net"].median(),
                          "untung%": 100 * (x["net"] > 0).mean(), "PF": w / l if l else np.nan,
                          "hari": x["hold"].mean(), "per_hari_bp": 1e4 * x["net"].sum() / max(x["hold"].sum(), 1)})
    s = r.groupby("rule").apply(agg, include_groups=False)
    s.insert(0, "strategi", [NAMES[k] for k in s.index])
    return s.round(2)


def main():
    ih = load_ihsg().set_index("date")["close"]
    trend = ih.rolling(50).mean() > ih.rolling(200).mean()
    OUT.mkdir(parents=True, exist_ok=True)
    disc = run("long", "2004-01-01", "2020-12-31", 10e9, trend)
    val = run("wide", "2021-09-02", "2026-10-30", 30e9, trend)
    disc.to_csv(OUT / "exit_lab_disc.csv.gz", index=False, compression="gzip")
    val.to_csv(OUT / "exit_lab_val.csv.gz", index=False, compression="gzip")
    pd.set_option("display.width", 240)
    sd = summarize(disc)
    print("=== PILIH: data lama 2004-2020 (58 saham) ===")
    print(sd.to_string())
    ok = sd[(sd["n"] >= 100) & (sd["median%"] > 0)]
    chosen = ok["rata%"].idxmax() if len(ok) else sd["rata%"].idxmax()
    print("\nTERPILIH dari data lama:", chosen, NAMES[chosen], "(syarat median>0 terpenuhi)" if len(ok) else "(tidak ada yang median>0)")
    sv = summarize(val)
    print("\n=== CEK: data baru 2021-09 -> 2026-10 (130 saham), semua sinyal ===")
    print(sv.to_string())
    print("\n=== CEK: data baru, hanya saat filter IHSG ON ===")
    print(summarize(val[val["ihsg_on"]]).to_string())
    print("\n=== CEK: data baru, hanya Des 2025 -> Okt 2026 ===")
    print(summarize(val[val["date"] >= "2025-12-01"]).to_string())


if __name__ == "__main__":
    main()
