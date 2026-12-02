"""Perbandingan 6 aturan jual pada semua trade di tabel `trades` + baseline entri acak (DESKRIPTIF, bukan uji lolos/gagal).

Pakai: python3 quant/research_exit_variants.py <out.json>
Bar harian, versi konservatif. Dua mode masuk:
  - 'close'  (utama): masuk di harga catatan trade (= close hari sinyal), simulasi mulai bar berikutnya (semua bar penuh).
  - 'open'   (cek) : masuk di open hari berikutnya; di hari masuk hanya stop awal & TP yang dicek, puncak dari high hari
                     masuk diabaikan (urutan intrahari tak diketahui), bila stop & TP sama-sama kena -> stop dulu.
Biaya 0,8% round-trip. Maks 40 bar setelah masuk -> keluar di close. Trade tabel `trades` yang belum selesai di akhir data dinilai di close terakhir
(bukan dibuang: membuang yang belum kena TP = bias sensor). Baseline acak tidak terpengaruh (event dipotong 41 bar sebelum akhir).
Aturan 'T5->x' = trailing 5% yang merapat ke x% setelah puncak >= entry +10% (sama dengan LOCKED_RULE bila x = 2,5).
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
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))
from run_forward import load_prices_fresh  # noqa: E402
import load_data as L  # noqa: E402

FEE = 0.8
MAXH = 40
RULES = {
    "TP3 tanpa stop": dict(kind="tp", tp=0.03, sl=None),
    "TP3 + stop 5%": dict(kind="tp", tp=0.03, sl=0.05),
    "T5->2": dict(kind="trail", pct=0.05, after=0.10, tight=0.02),
    "T5->2,5 (terkunci)": dict(kind="trail", pct=0.05, after=0.10, tight=0.025),
    "T5->3": dict(kind="trail", pct=0.05, after=0.10, tight=0.03),
    "T3 langsung": dict(kind="trail", pct=0.03, after=None, tight=None),
}


def tick(p):
    return 1 if p < 200 else 2 if p < 500 else 5 if p < 2000 else 10 if p < 5000 else 25


def tfloor(x):
    t = tick(x)
    return np.floor(x / t + 1e-9) * t


def tceil(x):
    t = tick(x)
    return np.ceil(x / t - 1e-9) * t


def simulate(o, h, l, c, j0, entry, rule, same_day, mtm=False):
    """Return (pct_gross, hold_bars, reason). Bila data habis sebelum selesai: None, atau (mtm=True) dinilai di close terakhir."""
    n = len(c)
    kind = rule["kind"]
    if kind == "trail":
        stop = tfloor(entry * (1 - rule["pct"]))
        target = None
    else:
        stop = tfloor(entry * (1 - rule["sl"])) if rule["sl"] else None
        target = tceil(entry * (1 + rule["tp"]))
    peak = entry
    for k in range(j0, min(n, j0 + MAXH + 1)):
        if same_day and k == j0:
            if stop is not None and l[k] <= stop:
                return (stop / entry - 1) * 100, 0, "stop"
            if target is not None and h[k] >= target:
                return (target / entry - 1) * 100, 0, "tp"
        else:
            if stop is not None:
                if o[k] <= stop:
                    return (o[k] / entry - 1) * 100, k - j0 + 1, "gap"
                if l[k] <= stop:
                    return (stop / entry - 1) * 100, k - j0 + 1, "stop"
            if target is not None:
                if o[k] >= target:
                    return (o[k] / entry - 1) * 100, k - j0 + 1, "tp"
                if h[k] >= target:
                    return (target / entry - 1) * 100, k - j0 + 1, "tp"
            if kind == "trail" and h[k] > peak:
                peak = h[k]
                dist = rule["tight"] if (rule["after"] is not None and peak >= entry * (1 + rule["after"])) else rule["pct"]
                stop = max(stop, tfloor(peak * (1 - dist)))
        if k == j0 + MAXH:
            return (c[k] / entry - 1) * 100, k - j0 + 1, "waktu"
    if mtm:
        return (c[n - 1] / entry - 1) * 100, n - j0, "belum selesai"
    return None


def run_set(bars, items, mode, mtm=False):
    """items: list of dict(code, i, entry). Hasil: DataFrame per (item, aturan)."""
    out = []
    for it in items:
        o, h, l, c = bars[it["code"]]
        i = it["i"]
        if i + 1 >= len(c):
            continue
        if mode == "close":
            entry, j0, same = it["entry"], i + 1, False
        else:
            entry, j0, same = o[i + 1], i + 1, True
        if not entry or entry <= 0:
            continue
        for name, rule in RULES.items():
            r = simulate(o, h, l, c, j0, entry, rule, same, mtm)
            if r is not None:
                out.append(dict(**{k: it[k] for k in it if k != "entry"}, aturan=name, net=r[0] - FEE, hold=r[1], alasan=r[2]))
    return pd.DataFrame(out)


def boot_ci(x, B=3000, seed=12345):
    wk = pd.to_datetime(x.d).dt.strftime("%G-%V")
    agg = pd.DataFrame({"wk": wk.values, "net": x.net.values}).groupby("wk").net.agg(["sum", "count"])
    s, n = agg["sum"].values, agg["count"].values
    rng = np.random.default_rng(seed)
    m = np.array([s[k].sum() / n[k].sum() for k in (rng.integers(0, len(s), len(s)) for _ in range(B))])
    return round(float(np.percentile(m, 2.5)), 2), round(float(np.percentile(m, 97.5)), 2)


def table(df, by, ci=False):
    rows = []
    for key, g in df.groupby(by):
        w, lo = g.net[g.net > 0].sum(), -g.net[g.net < 0].sum()
        r = dict(zip(by if isinstance(by, list) else [by], key if isinstance(key, tuple) else [key]))
        r.update(n=len(g), mean=round(g.net.mean(), 2), median=round(g.net.median(), 2), win=round(100 * (g.net > 0).mean(), 1),
                 PF=round(w / lo, 2) if lo > 0 else None, hold=round(g.hold.mean(), 1), kena_stop=round(100 * g.alasan.isin(["stop", "gap"]).mean()),
                 kena_tp=round(100 * (g.alasan == "tp").mean()), habis_waktu=round(100 * (g.alasan == "waktu").mean()),
                 belum=round(100 * (g.alasan == "belum selesai").mean()), p5=round(g.net.quantile(0.05), 1), terburuk=round(g.net.min(), 1))
        if ci and len(g) >= 30:
            r["ci95"] = boot_ci(g)
        rows.append(r)
    return pd.DataFrame(rows)


def load_raw():
    """Bar harian MENTAH (tanpa penyesuaian aksi korporasi), sumber sama dengan load_prices_fresh()."""
    conn = L.get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute("""SELECT s.code ticker, DATE_FORMAT(sp.price_date,'%Y-%m-%d') date, sp.open, sp.high, sp.low, sp.close, sp.volume
                           FROM stock_prices sp JOIN stocks s ON s.id = sp.stock_id WHERE sp.source = 'yahoo_history_incremental'""")
            df = pd.DataFrame(cur.fetchall())
    finally:
        conn.close()
    for c in ["open", "high", "low", "close", "volume"]:
        df[c] = pd.to_numeric(df[c], errors="coerce")
    return df.drop_duplicates(["ticker", "date"], keep="last").sort_values(["ticker", "date"]).reset_index(drop=True)


def main(out):
    px = load_prices_fresh()                      # disesuaikan aksi korporasi (dipakai untuk simulasi)
    raw = load_raw()
    raw["date"] = pd.to_datetime(raw["date"])
    # rasio penyesuaian per (ticker, tanggal): harga entry di tabel trades itu MENTAH, bar simulasi disesuaikan
    rat = px[["ticker", "date", "close"]].merge(raw[["ticker", "date", "close"]], on=["ticker", "date"], suffixes=("_adj", "_raw"))
    rat["r"] = rat.close_adj / rat.close_raw
    ratio = {(t, d.strftime("%Y-%m-%d")): r for t, d, r in zip(rat.ticker, rat.date, rat.r)}
    bars, idx, dates = {}, {}, {}
    for code, g in px.groupby("ticker"):
        g = g.sort_values("date").reset_index(drop=True)
        bars[code] = tuple(g[k].values.astype(float) for k in ["open", "high", "low", "close"])
        dates[code] = g["date"].dt.strftime("%Y-%m-%d").values
        idx[code] = {d: i for i, d in enumerate(dates[code])}

    conn = L.get_conn()
    with conn.cursor() as cur:
        cur.execute("""SELECT id, ticker, strategy_label, is_real, DATE_FORMAT(entry_date,'%Y-%m-%d') ed, entry_price
                       FROM trades WHERE status='closed' AND entry_price>0""")
        tr = pd.DataFrame(cur.fetchall())
    tr["entry_price"] = pd.to_numeric(tr.entry_price)
    items = []
    for r in tr.itertuples():
        i = idx.get(r.ticker, {}).get(r.ed)
        if i is None:
            continue
        grup = f"NYATA ({r.strategy_label})" if r.is_real == 1 else r.strategy_label
        items.append(dict(code=r.ticker, i=i, entry=float(r.entry_price) * ratio.get((r.ticker, r.ed), 1.0), d=r.ed, grup=grup, tid=int(r.id), real=int(r.is_real)))
    res = {"n_trade_dipetakan": len(items)}
    for mode in ["close", "open"]:
        df = run_set(bars, items, mode, mtm=True)
        sim = df[df.real == 0]
        ded = sim.sort_values("tid").drop_duplicates(["code", "d", "aturan"], keep="first")   # satu sinyal = satu baris
        res[mode] = {
            "semua_simulasi_unik": table(ded, ["aturan"], ci=True).to_dict("records"),
            "per_strategi": table(sim, ["grup", "aturan"]).to_dict("records"),
            "nyata_6_trade": table(df[df.real == 1], ["aturan"]).to_dict("records"),
        }
    # --- baseline: entri ACAK (tanpa keunggulan), semesta likuid 2021-01..2025-11, satu per saham per 5 bar
    base = []
    for code, (o, h, l, c) in bars.items():
        n = len(c)
        if n < 120:
            continue
        v = px.loc[px.ticker == code].sort_values("date").volume.values.astype(float)
        medval = pd.Series(c * v).shift(1).rolling(60).median().values
        last = -99
        for i in range(60, n - MAXH - 1):
            d = dates[code][i]
            if d < "2021-01-04" or d > "2025-11-28" or not medval[i] >= 20e9 or c[i - 1] < 50 or i - last < 5:
                continue
            base.append(dict(code=code, i=i, entry=float(c[i]), d=d))
            last = i
    bdf = run_set(bars, base, "close")
    res["baseline_acak_close"] = {"n_event": len(base), "tabel": table(bdf, ["aturan"], ci=True).to_dict("records")}
    json.dump(res, open(out, "w"), indent=1, default=str)

    def show(title, recs, cols):
        print("\n" + title)
        print(pd.DataFrame(recs)[cols].to_string(index=False))

    cols = ["aturan", "n", "mean", "median", "win", "PF", "hold", "kena_stop", "kena_tp", "habis_waktu", "belum", "p5", "terburuk", "ci95"]
    for mode, name in [("close", "MASUK DI HARGA CATATAN (close sinyal)"), ("open", "MASUK DI OPEN BESOK (cek)")]:
        show(f"== SEMUA SIMULASI UNIK — {name} ==", res[mode]["semua_simulasi_unik"], cols)
    show("== BASELINE ENTRI ACAK 2021-2025 (tanpa keunggulan) ==", res["baseline_acak_close"]["tabel"], cols)
    pv = pd.DataFrame(res["close"]["per_strategi"]).pivot(index="grup", columns="aturan", values="mean")
    pn = pd.DataFrame(res["close"]["per_strategi"]).groupby("grup").n.max()
    pv.insert(0, "n", pn)
    print("\n== RATA2 NET PER STRATEGI (masuk di harga catatan) ==")
    print(pv.round(2).to_string())
    pv = pd.DataFrame(res["close"]["per_strategi"]).pivot(index="grup", columns="aturan", values="PF")
    print("\n== PROFIT FACTOR PER STRATEGI ==")
    print(pv.round(2).to_string())


if __name__ == "__main__":
    main(sys.argv[1])
