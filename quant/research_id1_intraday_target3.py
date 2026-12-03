"""
ID1 (eksploratif) -- "target 3% per hari" dan "tembus resisten" pada bar 5 menit (intraday_prices).

Definisi ditulis sebelum hasil dilihat; semua varian dilaporkan, tidak ada yang dipilih/di-tuning.
Data hanya ~60 hari bursa (satu rezim pasar), jadi hasil ini bukan validasi OOS.

Entry (maks 1 per saham per hari), beli di open bar BERIKUTNYA + 1 tick (hajar offer):
  A_jam0915   : beli tiap saham tiap hari pukul 09:15 (patokan "konsisten tiap hari")
  B_higherlow : 09:10-11:00, bar sebelumnya koreksi tanpa menjebol low hari itu, lalu close di atas high bar itu
  C_tembus    : 10:00-15:00, close pertama di atas high 09:00-09:55
  D_tembusvol : C dengan volume bar >= 2x rata-rata bar sebelumnya hari itu
  E_tembus4h  : 09:05-15:00, close pertama di atas high tertinggi 4 hari sebelumnya
  F_tembus4hv : E dengan volume bar >= 2x
Keluar di hari yang sama: TP +3% (limit), opsional stop -2%/-3% (jual stop - 1 tick), selain itu close terakhir.
Dalam satu bar stop dicek dulu. Biaya fee 0,4% bolak-balik.
Patokan pembanding: semua saham universe yang dibeli pada tanggal dan jam yang sama dengan sinyal.
Universe: rata-rata nilai transaksi hari-hari sebelumnya (maks 20, min 5) >= Rp50 M, harga >= 100.

Jalankan: python3 quant/research_id1_intraday_target3.py  ->  output/research/id1/result.json
"""

from __future__ import annotations

import json
import math
from collections import defaultdict
from pathlib import Path

import numpy as np
import pandas as pd
import pymysql

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "output" / "research" / "id1"
FEE = 0.004
TP = 0.03
EXITS = {"tp3_tanpa_stop": None, "tp3_stop2": 0.02, "tp3_stop3": 0.03}
MIN_VALUE = 50e9
SEED = 20261203


def tick(p: float) -> int:
    return 1 if p < 200 else 2 if p < 500 else 5 if p < 2000 else 10 if p < 5000 else 25


def load() -> pd.DataFrame:
    conn = pymysql.connect(host="127.0.0.1", user="root", password="", database="sentimena_dashboard", port=3306)
    try:
        cur = conn.cursor()
        cur.execute("select stock_code, bar_time, open, high, low, close, volume from intraday_prices "
                    "where `interval`='5m' and close > 0 and open > 0 order by stock_code, bar_time")
        df = pd.DataFrame(cur.fetchall(), columns=["code", "t", "o", "h", "l", "c", "v"])
    finally:
        conn.close()
    for k in ["o", "h", "l", "c", "v"]:
        df[k] = df[k].astype(float)
    df["t"] = pd.to_datetime(df["t"])
    df = df[(df.t.dt.second == 0) & (df.t.dt.minute % 5 == 0) & ~df.code.isin(["IHSG", "JKSE", "^JKSE"])]
    df["date"] = df.t.dt.strftime("%Y-%m-%d")
    df["hm"] = df.t.dt.strftime("%H:%M")
    return df


def build_days(df: pd.DataFrame) -> dict:
    days = {}
    for code, g in df.groupby("code", sort=False):
        values, highs = [], []
        for date, d in g.groupby("date", sort=True):
            o, h, l, c, v = (d[k].to_numpy() for k in ["o", "h", "l", "c", "v"])
            hm = d.hm.to_numpy()
            eligible = (len(values) >= 5 and np.mean(values[-20:]) >= MIN_VALUE and len(d) >= 30
                        and hm[0] == "09:00" and o[0] >= 100)
            if eligible:
                days[(code, date)] = {"o": o, "h": h, "l": l, "c": c, "v": v, "hm": hm,
                                      "high4": max(highs[-4:]) if len(highs) >= 4 else None}
            values.append(float((c * v).sum()))
            highs.append(float(h.max()))
    return days


def trade(d: dict, i: int, stop: float | None) -> tuple[float, str]:
    """Beli di open bar i (+1 tick). Kembalikan (return bersih setelah fee, alasan keluar)."""
    entry = d["o"][i] + tick(d["o"][i])
    target = entry * (1 + TP)
    target = math.ceil(target / tick(target) - 1e-9) * tick(target)
    level = None
    if stop is not None:
        level = entry * (1 - stop)
        level = math.floor(level / tick(level) + 1e-9) * tick(level)
    price, why = d["c"][-1], "tutup"
    for j in range(i, len(d["o"])):
        o, h, l = d["o"][j], d["h"][j], d["l"][j]
        if level is not None and l <= level:
            fill = min(o, level) if j > i else level
            price, why = fill - tick(fill), "stop"
            break
        if h >= target:
            price, why = (max(o, target) if j > i else target), "tp"
            break
    return price / entry - 1 - FEE, why


def gross_return(d: dict, i: int) -> float:
    entry = d["o"][i]
    return TP if d["h"][i:].max() >= entry * (1 + TP) else d["c"][-1] / entry - 1


def signals(d: dict) -> dict[str, tuple[int, float | None]]:
    """strategi -> (indeks bar entry, level resisten yang ditembus)."""
    o, h, l, c, v, hm = (d[k] for k in ["o", "h", "l", "c", "v", "hm"])
    n = len(o)
    out: dict[str, tuple[int, float | None]] = {}

    def add(name: str, i: int, level: float | None) -> None:
        if name not in out and i + 1 < n and hm[i + 1] <= "15:00":
            out[name] = (i + 1, level)

    idx = np.flatnonzero(hm == "09:15")
    if len(idx):
        out["A_jam0915"] = (int(idx[0]), None)
    morning = h[hm < "10:00"].max() if (hm < "10:00").any() else None
    for i in range(2, n):
        if "09:10" <= hm[i] <= "11:00" and l[i - 1] < l[i - 2] and l[i - 1] > l[: i - 1].min() and c[i] > h[i - 1]:
            add("B_higherlow", i, None)
    for i in range(1, n):
        surge = v[i] >= 2 * v[:i].mean() if v[:i].mean() > 0 else False
        if morning is not None and "10:00" <= hm[i] < "15:00" and c[i] > morning:
            if "C_tembus" not in out:
                add("C_tembus", i, morning)
            if surge:
                add("D_tembusvol", i, morning)
        r = d["high4"]
        # hanya bila hari itu dibuka di bawah/ pada resisten (kalau sudah gap di atasnya bukan "menembus")
        if r is not None and o[0] <= r and "09:05" <= hm[i] < "15:00" and c[i] > r:
            if "E_tembus4h" not in out:
                add("E_tembus4h", i, r)
            if surge:
                add("F_tembus4hv", i, r)
    return out


def stats(rows: list[dict], key: str, dates: list[str], rng: np.random.Generator) -> dict:
    net = np.array([r[key][0] for r in rows])
    why = [r[key][1] for r in rows]
    by_day: dict[str, list[float]] = defaultdict(list)
    excess: dict[str, list[float]] = defaultdict(list)
    for r in rows:
        by_day[r["date"]].append(r[key][0])
        excess[r["date"]].append(r[key][0] - r["base_" + key])
    ex = np.array([np.mean(x) for x in excess.values()])
    gain, loss = net[net > 0].sum(), -net[net < 0].sum()
    # satu sinyal acak per hari, modal penuh, 1000 lintasan
    ends = np.ones(1000)
    for day in dates:
        if day in by_day:
            ends *= 1 + rng.choice(np.array(by_day[day]), size=1000)
    half = dates[len(dates) // 2]
    return {
        "n": len(net), "hari": len(by_day),
        "kena_tp_pct": 100 * why.count("tp") / len(net), "kena_stop_pct": 100 * why.count("stop") / len(net),
        "untung_pct": 100 * float((net > 0).mean()),
        "rata2_pct": 100 * float(net.mean()), "median_pct": 100 * float(np.median(net)),
        "terburuk_pct": 100 * float(net.min()), "profit_factor": float(gain / loss) if loss else None,
        "rata2_patokan_pct": 100 * float(np.mean([r["base_" + key] for r in rows])),
        "t_selisih_per_hari": (float(ex.mean() / (ex.std(ddof=1) / math.sqrt(len(ex))))
                               if len(ex) > 2 and np.abs(ex).max() > 1e-9 else None),   # A = patokannya sendiri
        "paruh1_rata2_pct": 100 * float(np.mean([r[key][0] for r in rows if r["date"] < half] or [np.nan])),
        "paruh2_rata2_pct": 100 * float(np.mean([r[key][0] for r in rows if r["date"] >= half] or [np.nan])),
        "modal_akhir_per_100_median": 100 * float(np.median(ends)),
        "modal_akhir_per_100_p5": 100 * float(np.percentile(ends, 5)),
        "modal_akhir_per_100_p95": 100 * float(np.percentile(ends, 95)),
    }


def main() -> None:
    days = build_days(load())
    dates = sorted({d for _, d in days})
    by_date: dict[str, list[dict]] = defaultdict(list)
    for (_, date), d in days.items():
        by_date[date].append(d)

    cache: dict[tuple, float] = {}

    def baseline(date: str, hm: str, name: str) -> float:
        k = (date, hm, name)
        if k not in cache:
            res = []
            for d in by_date[date]:
                j = np.flatnonzero(d["hm"] == hm)
                if len(j):
                    res.append(trade(d, int(j[0]), EXITS[name])[0])
            cache[k] = float(np.mean(res))
        return cache[k]

    rows: dict[str, list[dict]] = defaultdict(list)
    for (code, date), d in sorted(days.items(), key=lambda kv: (kv[0][1], kv[0][0])):
        for strat, (i, level) in signals(d).items():
            r = {"code": code, "date": date, "i": i, "hm": str(d["hm"][i])}
            for name, stop in EXITS.items():
                r[name] = trade(d, i, stop)
                r["base_" + name] = baseline(date, r["hm"], name)
            entry = d["o"][i] + tick(d["o"][i])
            top = d["h"][i:].max() / entry - 1
            r.update(naik1=top >= 0.01, naik2=top >= 0.02, naik3=top >= 0.03,
                     gagal=None if level is None else bool(d["c"][-1] <= level))
            rows[strat].append(r)

    rng = np.random.default_rng(SEED)
    result = {"periode": [dates[0], dates[-1]], "hari": len(dates), "saham": len({c for c, _ in days}),
              "saham_hari": len(days), "strategi": {}, "dewa": {}}
    for strat in sorted(rows):
        rr = rows[strat]
        block = {name: stats(rr, name, dates, rng) for name in EXITS}
        block["setelah_entry"] = {
            "sempat_naik_1pct": 100 * float(np.mean([r["naik1"] for r in rr])),
            "sempat_naik_2pct": 100 * float(np.mean([r["naik2"] for r in rr])),
            "sempat_naik_3pct": 100 * float(np.mean([r["naik3"] for r in rr])),
            "tutup_balik_di_bawah_resisten": (100 * float(np.mean([r["gagal"] for r in rr]))
                                              if rr[0]["gagal"] is not None else None),
        }
        # diagnostik biaya: sama, tapi tanpa fee dan tanpa tick (beli di open, jual persis di level)
        gross = [gross_return(days[(r["code"], r["date"])], r["i"]) for r in rr]
        block["tanpa_biaya_tp3_tanpa_stop_rata2_pct"] = 100 * float(np.mean(gross))
        result["strategi"][strat] = block
        mine = [r for r in rr if r["code"] == "DEWA"]
        if mine:
            result["dewa"][strat] = {
                "n": len(mine), "sempat_naik_3pct": sum(bool(r["naik3"]) for r in mine),
                "gagal_tembus": sum(bool(r["gagal"]) for r in mine) if mine[0]["gagal"] is not None else None,
                **{name: round(100 * float(np.mean([r[name][0] for r in mine])), 2) for name in EXITS},
            }

    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / "result.json").write_text(json.dumps(result, indent=2), encoding="utf-8")
    print(json.dumps(result, indent=1))


if __name__ == "__main__":
    main()
