"""PC1: antrean beli di support setelah jatuh tajam. Protokol terkunci: docs/research/POST_CRASH_SUPPORT_PROTOCOL.md.

Pakai: python3 quant/research_pc1_postcrash_support.py <all_daily.csv> <out.json>
Jalankan SEKALI. Jangan ubah parameter setelah melihat hasil.
"""
import json
import sys

import numpy as np
import pandas as pd

EXCLUDE = {"BUMI", "DEWA", "ENRG", "BRPT"}
START = "2021-01-01"
MIN_VALUE = 20e9
MIN_PRICE = 50
CRASH = -0.07
VOL_MULT = 2.0
STAB = 0.98
LIMIT_UP = 1.01
BREAK = 0.975
WINDOW = range(3, 13)
MAX_HOLD = 40
FEE = 0.8
PRE_CRASH_QUIET = 25


def tick(p):
    return 1 if p < 200 else 2 if p < 500 else 5 if p < 2000 else 10 if p < 5000 else 25


def tfloor(x):
    t = tick(x)
    return np.floor(x / t + 1e-9) * t


def exit_sim(o, h, l, c, j, entry):
    """Keluar harian konservatif. Return (pct_gross, index_keluar) atau None bila data habis sebelum selesai."""
    n = len(c)
    stop0 = tfloor(entry * 0.95)
    if l[j] <= stop0:
        return (stop0 / entry - 1) * 100, j
    peak = entry
    for k in range(j + 1, min(n, j + MAX_HOLD + 1)):
        pct = 0.025 if peak >= entry * 1.10 else 0.05
        stop = tfloor(peak * (1 - pct))
        if o[k] <= stop:
            return (o[k] / entry - 1) * 100, k
        if l[k] <= stop:
            return (stop / entry - 1) * 100, k
        peak = max(peak, h[k])
        if k == j + MAX_HOLD:
            return (c[k] / entry - 1) * 100, k
    return None


def try_order(o, h, l, c, first, S):
    """Antrean di floor_tick(S*1,01) berlaku hari first..first+9. Return (j, harga_isi) atau None."""
    limit = tfloor(S * LIMIT_UP)
    floor_break = tfloor(S * BREAK)
    n = len(c)
    for j in range(first, min(n, first + len(WINDOW))):
        if j > first and c[j - 1] < S * BREAK:
            return None
        if l[j] <= limit:
            fill = min(limit, o[j])
            return None if fill < floor_break else (j, fill)
    return None


def main(path, out):
    df = pd.read_csv(path).sort_values(["code", "d"])
    test, ctrl = [], []
    for code, g in df.groupby("code"):
        if code in EXCLUDE or len(g) < 250:
            continue
        d = g.d.values
        o, h, l, c, v = (g[k].values.astype(float) for k in ["o", "h", "l", "c", "v"])
        n = len(c)
        val = c * v
        ma20 = pd.Series(c).rolling(20).mean().values
        ret = np.r_[np.nan, c[1:] / c[:-1] - 1]
        crash_day = ret <= CRASH
        vavg20 = pd.Series(v).shift(1).rolling(20).mean().values
        medval = pd.Series(val).shift(1).rolling(60).median().values
        last_ev = -99
        for i in range(61, n - 14):
            if d[i] < START or medval[i] < MIN_VALUE or c[i - 1] < MIN_PRICE:
                continue
            # --- uji ---
            if crash_day[i] and v[i] >= VOL_MULT * vavg20[i] and i - last_ev >= 10:
                last_ev = i
                if min(l[i + 1], l[i + 2]) >= l[i] * STAB:
                    S = min(l[i : i + 3])
                    fill = try_order(o, h, l, c, i + 3, S)
                    if fill:
                        r = exit_sim(o, h, l, c, fill[0], fill[1])
                        if r:
                            test.append(dict(code=code, t0=d[i], fill=d[fill[0]], gross=r[0], net=r[0] - FEE, hold=r[1] - fill[0]))
            # --- kontrol: pivot support di saham turun pelan ---
            if (l[i] == min(l[i - 9 : i + 1]) and c[i] < ma20[i] and not crash_day[i - PRE_CRASH_QUIET : i + 1].any()):
                if min(l[i + 1], l[i + 2]) >= l[i] * STAB:
                    S = min(l[i : i + 3])
                    fill = try_order(o, h, l, c, i + 3, S)
                    if fill:
                        r = exit_sim(o, h, l, c, fill[0], fill[1])
                        if r:
                            ctrl.append(dict(code=code, t0=d[i], fill=d[fill[0]], gross=r[0], net=r[0] - FEE, hold=r[1] - fill[0]))
    T, C = pd.DataFrame(test), pd.DataFrame(ctrl)
    rng = np.random.default_rng(12345)

    def boot(x):
        x = x.copy()
        x["wk"] = pd.to_datetime(x.t0).dt.strftime("%G-%V")
        groups = [grp.net.values for _, grp in x.groupby("wk")]
        means = []
        for _ in range(5000):
            pick = rng.integers(0, len(groups), len(groups))
            s = np.concatenate([groups[k] for k in pick])
            means.append(s.mean())
        return float(np.percentile(means, 2.5)), float(np.percentile(means, 97.5))

    def summ(x):
        lo, hi = boot(x)
        return dict(n=len(x), mean=round(x.net.mean(), 2), median=round(x.net.median(), 2), win=round(100 * (x.net > 0).mean(), 1), ci_lo=round(lo, 2), ci_hi=round(hi, 2))

    res = {"uji": summ(T), "kontrol": summ(C)}
    T["year"] = T.t0.str[:4]
    res["uji_per_tahun"] = {y: dict(n=len(g), mean=round(g.net.mean(), 2), win=round(100 * (g.net > 0).mean(), 1)) for y, g in T.groupby("year")}
    C["year"] = C.t0.str[:4]
    res["kontrol_per_tahun"] = {y: dict(n=len(g), mean=round(g.net.mean(), 2), win=round(100 * (g.net > 0).mean(), 1)) for y, g in C.groupby("year")}
    big = T.groupby("t0").size().sort_values(ascending=False)
    top_date = big.index[0]
    res["klaster_terbesar"] = dict(tanggal=top_date, n=int(big.iloc[0]))
    res["uji_tanpa_klaster_terbesar"] = summ(T[T.t0 != top_date])
    res["selisih_uji_kontrol"] = round(T.net.mean() - C.net.mean(), 2)
    ok = [
        res["uji"]["mean"] > 0 and res["uji"]["ci_lo"] > 0,
        res["selisih_uji_kontrol"] >= 1.0,
        sum(1 for y, s in res["uji_per_tahun"].items() if s["n"] >= 20 and s["mean"] > 0) >= 3,
        res["uji_tanpa_klaster_terbesar"]["mean"] > 0,
        res["uji"]["n"] >= 60,
    ]
    res["kriteria"] = dict(zip(["1_mean_ci>0", "2_selisih>=1", "3_tiga_tahun>0", "4_tanpa_klaster>0", "5_n>=60"], map(bool, ok)))
    res["LOLOS"] = bool(all(ok))
    json.dump(res, open(out, "w"), indent=1, default=str)
    T.to_csv(out.replace(".json", "_uji.csv"), index=False)
    print(json.dumps(res, indent=1, default=str))


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2])
