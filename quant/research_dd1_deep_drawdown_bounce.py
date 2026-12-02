"""DD1: pantulan setelah jatuh dalam dari high 20 hari. Protokol terkunci: docs/research/DEEP_DRAWDOWN_BOUNCE_PROTOCOL.md

Pakai: python3 quant/research_dd1_deep_drawdown_bounce.py <out.json>
Jalankan SEKALI. Jangan ubah parameter setelah melihat hasil.
"""
import json
import sys
import warnings
from pathlib import Path

import numpy as np
import pandas as pd

warnings.filterwarnings("ignore")
ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "quant" / "forward_basket"))
from run_forward import load_prices_fresh  # noqa: E402

CORE = {"BUMI", "DEWA", "ENRG", "RAJA", "BRPT"}
START, END_OOS = "2021-01-04", "2025-11-28"
REF_START = "2025-12-01"
MIN_VALUE, MIN_PRICE = 20e9, 50
DD_TEST = -30.0
CTRL_LO, CTRL_HI = -20.0, -10.0   # kontrol B: dd20 di (-20, -10]
GAP = 5                            # satu event per saham per 5 hari bursa
HOLD = 3                           # keluar di close t+3
FEE = 0.8
SPLIT_GUARD = 0.40
MAX_HOLD_TRAIL = 40


def tick(p):
    return 1 if p < 200 else 2 if p < 500 else 5 if p < 2000 else 10 if p < 5000 else 25


def tfloor(x):
    t = tick(x)
    return np.floor(x / t + 1e-9) * t


def trail_exit(o, h, l, c, j, entry):
    """Aturan jual terkunci chart, versi harian konservatif (sama dengan PC1). j = indeks hari masuk."""
    n = len(c)
    if l[j] <= tfloor(entry * 0.95):
        return (tfloor(entry * 0.95) / entry - 1) * 100
    peak = entry
    for k in range(j + 1, min(n, j + MAX_HOLD_TRAIL + 1)):
        pct = 0.025 if peak >= entry * 1.10 else 0.05
        stop = tfloor(peak * (1 - pct))
        if o[k] <= stop:
            return (o[k] / entry - 1) * 100
        if l[k] <= stop:
            return (stop / entry - 1) * 100
        peak = max(peak, h[k])
        if k == j + MAX_HOLD_TRAIL:
            return (c[k] / entry - 1) * 100
    return None


def build(px, ih_trend):
    ev = []   # semua hari likuid yang valid (kontrol A) + atribut
    for code, g in px.groupby("ticker"):
        g = g.sort_values("date").reset_index(drop=True)
        n = len(g)
        if n < 120:
            continue
        o, h, l, c, v = (g[k].values.astype(float) for k in ["open", "high", "low", "close", "volume"])
        d = g["date"].dt.strftime("%Y-%m-%d").values
        s = pd.Series
        dd20 = (c / s(h).rolling(20).max().values - 1) * 100
        atr14 = s((h - l) / np.where(c > 0, c, np.nan)).rolling(14).mean().values * 100
        medval = s(c * v).shift(1).rolling(60).median().values
        ret = np.r_[np.nan, c[1:] / c[:-1] - 1]
        bad = s((np.abs(ret) > SPLIT_GUARD).astype(float)).rolling(21, min_periods=1).max().values > 0
        for i in range(60, n - HOLD):
            if not (medval[i] >= MIN_VALUE and c[i - 1] >= MIN_PRICE) or bad[i] or not (o[i + 1] > 0):
                continue
            net = (c[i + HOLD] / o[i + 1] - 1) * 100 - FEE
            ev.append((code, d[i], i, dd20[i], atr14[i], net, ih_trend.get(d[i], np.nan)))
    df = pd.DataFrame(ev, columns=["code", "d", "i", "dd20", "atr14", "net", "trend"])
    return df


def thin(df, mask):
    """Satu event per saham per GAP hari bursa (berdasarkan indeks bar), yang pertama."""
    out = []
    for code, g in df[mask].groupby("code"):
        last = -99
        for r in g.sort_values("i").itertuples():
            if r.i - last >= GAP:
                out.append(r.Index)
                last = r.i
    return df.loc[out]


def boot_ci(x, seed=12345, B=5000):
    wk = pd.to_datetime(x.d).dt.strftime("%G-%V")
    agg = pd.DataFrame({"wk": wk.values, "net": x.net.values}).groupby("wk").net.agg(["sum", "count"])
    sums, cnts = agg["sum"].values, agg["count"].values
    rng = np.random.default_rng(seed)
    means = np.empty(B)
    for b in range(B):
        k = rng.integers(0, len(sums), len(sums))
        means[b] = sums[k].sum() / cnts[k].sum()
    return float(np.percentile(means, 2.5)), float(np.percentile(means, 97.5))


def summ(x, ci=True):
    if len(x) == 0:
        return dict(n=0)
    r = dict(n=int(len(x)), mean=round(x.net.mean(), 2), median=round(x.net.median(), 2), win=round(100 * (x.net > 0).mean(), 1))
    if ci and len(x) >= 10:
        lo, hi = boot_ci(x)
        r.update(ci_lo=round(lo, 2), ci_hi=round(hi, 2))
    return r


def trail_stats(px, ev):
    res = []
    by = {code: g.sort_values("date").reset_index(drop=True) for code, g in px.groupby("ticker")}
    for r in ev.itertuples():
        g = by[r.code]
        o, h, l, c = (g[k].values.astype(float) for k in ["open", "high", "low", "close"])
        out = trail_exit(o, h, l, c, r.i + 1, o[r.i + 1])
        if out is not None:
            res.append(out - FEE)
    s = pd.Series(res)
    return dict(n=int(len(s)), mean=round(s.mean(), 2), median=round(s.median(), 2), win=round(100 * (s > 0).mean(), 1)) if len(s) else dict(n=0)


def main(out):
    px = load_prices_fresh()
    ih = pd.read_csv(ROOT / "quant" / "forward_basket" / "cache" / "ihsg.csv", parse_dates=["date"]).sort_values("date").set_index("date")["close"]
    tr = (ih.rolling(50).mean() > ih.rolling(200).mean())
    ih_trend = {k.strftime("%Y-%m-%d"): bool(v) for k, v in tr.items()}
    allv = build(px, ih_trend)

    # ---- uji utama
    oos = allv[(allv.d >= START) & (allv.d <= END_OOS) & (~allv.code.isin(CORE))]
    test = thin(oos, oos.dd20 <= DD_TEST)
    atr_med = float(test.atr14.median())
    ctrlB = thin(oos, (oos.dd20 > CTRL_LO) & (oos.dd20 <= CTRL_HI) & (oos.atr14 >= atr_med))
    ctrlA = oos
    res = {"atr14_median_uji": round(atr_med, 2), "uji": summ(test), "kontrol_B": summ(ctrlB), "kontrol_A_semua_hari": summ(ctrlA, ci=False)}
    test = test.assign(year=test.d.str[:4])
    res["uji_per_tahun"] = {y: dict(n=int(len(g)), mean=round(g.net.mean(), 2), win=round(100 * (g.net > 0).mean(), 1)) for y, g in test.groupby("year")}
    big = test.groupby("d").size().sort_values(ascending=False)
    res["klaster_terbesar"] = dict(tanggal=str(big.index[0]), n=int(big.iloc[0]))
    res["uji_tanpa_klaster_terbesar"] = summ(test[test.d != big.index[0]])
    keep = test.sort_values("net").iloc[: len(test) - int(np.ceil(0.02 * len(test)))]
    res["uji_tanpa_2persen_terbaik"] = summ(keep)
    res["selisih_uji_kontrolB"] = round(test.net.mean() - ctrlB.net.mean(), 2)
    ok = [
        res["uji"]["n"] > 0 and res["uji"]["mean"] > 0 and res["uji"].get("ci_lo", -1) > 0,
        res["selisih_uji_kontrolB"] >= 1.0,
        sum(1 for y, s in res["uji_per_tahun"].items() if s["n"] >= 20 and s["mean"] > 0) >= 3,
        res["uji_tanpa_klaster_terbesar"].get("mean", -1) > 0,
        res["uji_tanpa_2persen_terbaik"].get("mean", -1) > 0,
        res["uji"]["n"] >= 100,
    ]
    res["kriteria"] = dict(zip(["1_mean_ci>0", "2_selisih>=1", "3_tiga_tahun>0", "4_tanpa_klaster>0", "5_tanpa_2persen_terbaik>0", "6_n>=100"], map(bool, ok)))
    res["LOLOS"] = bool(all(ok))

    # ---- hanya dilaporkan
    core_oos = allv[(allv.d >= START) & (allv.d <= END_OOS) & (allv.code.isin(CORE))]
    ref = allv[allv.d >= REF_START]
    res["laporan"] = {
        "dengan_filter_tren_IHSG": summ(test[test.trend == True]),  # noqa: E712
        "tanpa_filter_tren_IHSG": summ(test[test.trend == False]),  # noqa: E712
        "lima_saham_asal_ide_2021_2025": summ(thin(core_oos, core_oos.dd20 <= DD_TEST)),
        "referensi_2025-12_sampai_kini_semua_saham": summ(thin(ref, ref.dd20 <= DD_TEST)),
        "keluar_aturan_terkunci_chart_uji_utama": trail_stats(px, test),
    }
    json.dump(res, open(out, "w"), indent=1, default=str)
    print(json.dumps(res, indent=1, default=str))


if __name__ == "__main__":
    main(sys.argv[1])
