#!/usr/bin/env python3
"""MACD1: uji SUPER MACD IDX (Swing, harian). Aturan: ATURAN_TERKUNCI.md (dikunci 15 Des 2026 sebelum skrip ini ditulis)."""
from __future__ import annotations

import json
import sys
import warnings
from pathlib import Path

import numpy as np
import pandas as pd

warnings.filterwarnings("ignore")
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / "research_r5"))
import trend_stocks as T  # noqa: E402  (loader & pembersihan data R5 Bagian B)

PERIODS = {"P1": ("2004-01-01", "2012-12-31", "long"), "P2": ("2013-01-01", "2020-12-31", "long"),
           "P3": ("2021-09-02", "2026-11-30", "wide")}
SIDE_FEE = 0.004
SEED = 20261215
N_SIM = 200
N_BOOT = 2000
MIN_VALUE = 5e9
WARMUP = 250


def ema(s: pd.Series, n: int) -> pd.Series:
    return s.ewm(span=n, adjust=False).mean()


def macd_frame(c: pd.Series) -> tuple[pd.Series, pd.Series]:
    m = ema(c, 12) - ema(c, 26)
    return m, ema(m, 9)


def rsi14(c: pd.Series) -> pd.Series:
    d = c.diff()
    up = d.clip(lower=0).ewm(alpha=1 / 14, adjust=False).mean()
    dn = (-d.clip(upper=0)).ewm(alpha=1 / 14, adjust=False).mean()
    return 100 - 100 / (1 + up / dn.replace(0, np.nan))


def flags(df: pd.DataFrame) -> pd.DataFrame:
    """Padanan kode Pine, semua dari data sampai hari t."""
    d = df.sort_values("date").reset_index(drop=True)
    c, v = d["close"], d["volume"]
    macd, sig = macd_frame(c)
    bull = (macd > sig) & (macd.shift(1) <= sig.shift(1))
    bear = (macd < sig) & (macd.shift(1) >= sig.shift(1))
    wk = d["date"].dt.to_period("W")
    wclose = c.groupby(wk).last()
    wm, ws = macd_frame(wclose)
    htf_prev = (wm > ws).shift(1)  # candle mingguan sebelumnya yang sudah selesai
    htf_bull = wk.map(htf_prev).fillna(False).astype(bool)
    e50, e200 = ema(c, 50), ema(c, 200)
    trend = (c > e50) & (e50 > e200)
    rsi = rsi14(c)
    rsi_ok = (rsi >= 50) & (rsi <= 70)
    vol_ok = v >= 1.2 * v.rolling(20).mean().shift(1)
    liq = (c * v).rolling(20).mean().shift(1) >= MIN_VALUE
    valid = pd.Series(np.arange(len(d)) >= WARMUP, index=d.index)
    return pd.DataFrame({
        "date": d["date"], "close": c, "bull": bull & valid, "bear": bear & valid,
        "buy": bull & htf_bull & trend & rsi_ok & vol_ok & liq & valid,
        "liq": liq & valid, "liq_trend": liq & trend & valid,
    })


def exit_idx_array(bear: np.ndarray, last_ok: int) -> np.ndarray:
    """e[i] = indeks keluar bila masuk di close i: bearCross pertama di k>i, dieksekusi k+1; tertahan di last_ok."""
    n = len(bear)
    e = np.full(n, last_ok, dtype=int)
    nxt = None  # bearCross terdekat k > i
    for i in range(n - 1, -1, -1):
        if nxt is not None:
            e[i] = min(nxt + 1, last_ok)
        if bear[i]:
            nxt = i
    return e


def simulate(f: pd.DataFrame, sig_idx: np.ndarray, mode: str, start, end, fee: float) -> list[dict]:
    dates = f["date"].to_numpy()
    close = f["close"].to_numpy()
    in_end = np.where(dates <= np.datetime64(end))[0]
    if len(in_end) == 0:
        return []
    last_ok = int(in_end[-1])
    e_main = exit_idx_array(f["bear"].to_numpy(), last_ok)
    out, free_from = [], -1
    for s in sig_idx:
        if not (np.datetime64(start) <= dates[s] <= np.datetime64(end)) or s + 1 > last_ok:
            continue
        i = s + 1
        if i <= free_from:
            continue
        if mode == "main":
            x = int(e_main[i])
        elif mode == "hold20":
            x = min(i + 20, last_ok)
        elif mode == "stop15":
            x = int(e_main[i])
            hit = np.where(close[i + 1:x + 1] <= 0.85 * close[i])[0]
            if len(hit):
                x = i + 1 + int(hit[0])
        else:
            raise ValueError(mode)
        out.append({"i": i, "x": x, "date": pd.Timestamp(dates[i]), "hold": x - i,
                    "ret": close[x] / close[i] - 1 - 2 * fee})
        free_from = x
    return out


def stats(trades: list[dict], rng: np.random.Generator) -> dict:
    n = len(trades)
    if n == 0:
        return {"n": 0}
    r = np.array([t["ret"] for t in trades])
    gain, loss = r[r > 0].sum(), -r[r < 0].sum()
    order = np.sort(r)[::-1]
    months = pd.Series([t["date"].to_period("M") for t in trades])
    grp = pd.Series(r).groupby(months.values)
    sums, cnts = grp.sum().to_numpy(), grp.count().to_numpy()
    m = len(sums)
    boots = np.empty(N_BOOT)
    for b in range(N_BOOT):
        k = rng.integers(0, m, m)
        boots[b] = sums[k].sum() / cnts[k].sum()
    return {
        "n": n, "mean": float(r.mean()), "median": float(np.median(r)), "win": float((r > 0).mean()),
        "pf": float(gain / loss) if loss > 0 else float("inf"),
        "hold": float(np.mean([t["hold"] for t in trades])),
        "mean_ex_top3": float(order[3:].mean()) if n > 3 else float("nan"),
        "top5_share_of_gain": float(order[:5][order[:5] > 0].sum() / gain) if gain > 0 else float("nan"),
        "ci95": [float(np.percentile(boots, 2.5)), float(np.percentile(boots, 97.5))],
        "months": int(m),
    }


def main() -> None:
    rng = np.random.default_rng(SEED)
    universes = {k: T.load_universe(k) for k in ("long", "wide")}
    flag_cache = {k: {t: flags(df) for t, df in fr.items()} for k, fr in universes.items()}

    # uji tanpa-intip: tanda di hari t identik bila data setelah t dibuang
    chk = flag_cache["long"]
    bad = 0
    test_rng = np.random.default_rng(1)
    for t in list(chk)[:6]:
        full = chk[t]
        raw = universes["long"][t]
        for cut in test_rng.integers(400, len(full) - 5, 8):
            part = flags(raw.iloc[: cut + 1])
            for col in ("bull", "bear", "buy"):
                bad += int(bool(part[col].iloc[-1]) != bool(full[col].iloc[cut]))
    print(f"UJI TANPA-INTIP: {'LULUS' if bad == 0 else f'GAGAL ({bad} selisih)'}")
    assert bad == 0

    result: dict = {"lookahead_check": "pass", "periods": {}}
    for p, (start, end, kind) in PERIODS.items():
        fl = flag_cache[kind]
        res: dict = {}
        sig = {"main": "buy", "raw": "bull"}
        trades = {}
        for name, mode, col in (("main", "main", "buy"), ("raw", "main", "bull"), ("stop15", "stop15", "buy"),
                                ("hold20", "hold20", "buy")):
            tr = []
            for t, f in fl.items():
                idx = np.where(f[col].to_numpy())[0]
                for x in simulate(f, idx, mode, start, end, SIDE_FEE):
                    x["ticker"] = t
                    tr.append(x)
            trades[name] = tr
            res[name] = stats(tr, rng)
        for fee in (0.002, 0.006):
            tr = []
            for t, f in fl.items():
                tr += simulate(f, np.where(f["buy"].to_numpy())[0], "main", start, end, fee)
            res[f"fee{fee}"] = {k: v for k, v in stats(tr, rng).items() if k in ("n", "mean", "pf", "win")}

        # kontrol acak: satu hari acak per trade sinyal, saham sama, keluar dengan aturan yang sama
        pre = {}
        for t, f in fl.items():
            dates = f["date"].to_numpy()
            in_end = np.where(dates <= np.datetime64(end))[0]
            if len(in_end) == 0:
                continue
            last_ok = int(in_end[-1])
            e = exit_idx_array(f["bear"].to_numpy(), last_ok)
            close = f["close"].to_numpy()
            inper = (dates >= np.datetime64(start)) & (dates <= np.datetime64(end))
            ret = close[e] / close - 1 - 2 * SIDE_FEE  # indeks i = hari masuk
            elig = {}
            for key, col in (("KA", "liq"), ("KB", "liq_trend")):
                ok = np.where(f[col].to_numpy() & inper)[0]
                ok = ok[ok + 1 <= last_ok]
                elig[key] = ret[ok + 1]
            pre[t] = elig
        counts = pd.Series([t["ticker"] for t in trades["main"]]).value_counts()
        ctrl = {}
        for key in ("KA", "KB"):
            sims = []
            for _ in range(N_SIM):
                draws = []
                for t, c in counts.items():
                    pool = pre.get(t, {}).get(key, np.array([]))
                    if len(pool):
                        draws.append(pool[rng.integers(0, len(pool), c)])
                sims.append(float(np.concatenate(draws).mean()) if draws else float("nan"))
            sims = np.array(sims)
            real = res["main"].get("mean", float("nan"))
            ctrl[key] = {"mean_of_sims": float(np.nanmean(sims)), "p75": float(np.nanpercentile(sims, 75)),
                         "percentile_of_real": float((sims < real).mean() * 100)}
        res["control"] = ctrl
        res["tickers"] = int(counts.shape[0])
        m = res["main"]
        if m["n"]:
            res["gates"] = {
                "G1": m["mean"] > 0, "G2": m["pf"] >= 1.3, "G3": m["mean"] >= ctrl["KA"]["p75"],
                "G4": bool(m["mean_ex_top3"] > 0), "G5": m["n"] >= 100,
            }
        result["periods"][p] = res

    g = {p: result["periods"][p].get("gates") for p in ("P2", "P3")}
    if not all(g.values()):
        verdict = "DATA TIDAK CUKUP"
    elif any(not v["G5"] for v in g.values()):
        verdict = "DATA TIDAK CUKUP"
    elif all(all(v.values()) for v in g.values()):
        verdict = "LAYAK DIPAPER-TEST"
    elif all(v["G1"] and v["G4"] and sum(v.values()) >= 3 for v in g.values()):
        verdict = "LEMAH"
    else:
        verdict = "TIDAK LAYAK"
    result["verdict"] = verdict
    (HERE / "hasil.json").write_text(json.dumps(result, indent=2, default=float))

    pct = lambda x: f"{x * 100:+.2f}%"
    lines = [f"VONIS: {verdict}", ""]
    for p, res in result["periods"].items():
        start, end, _ = PERIODS[p]
        lines.append(f"== {p} {start} .. {end} ==")
        for name in ("main", "raw", "stop15", "hold20"):
            s = res[name]
            if s["n"] == 0:
                lines.append(f"  {name:7s} tidak ada trade")
                continue
            lines.append(f"  {name:7s} n={s['n']:5d} rata={pct(s['mean'])} median={pct(s['median'])} menang={s['win']*100:.0f}% "
                         f"PF={s['pf']:.2f} tahan={s['hold']:.0f}h tanpa3terbaik={pct(s['mean_ex_top3']) if s['n']>3 else '-'} "
                         f"CI95=[{pct(s['ci95'][0])},{pct(s['ci95'][1])}] 5terbaik={s['top5_share_of_gain']*100:.0f}% untung")
        for fee in (0.002, 0.006):
            s = res[f"fee{fee}"]
            if s["n"]:
                lines.append(f"  biaya {fee*100:.1f}%/sisi: rata={pct(s['mean'])} PF={s['pf']:.2f}")
        for key, c in res["control"].items():
            lines.append(f"  {key}: rata acak={pct(c['mean_of_sims'])} p75={pct(c['p75'])} persentil sinyal={c['percentile_of_real']:.0f}")
        lines.append(f"  saham berbeda={res['tickers']} gate={res.get('gates')}")
        lines.append("")
    (HERE / "hasil.txt").write_text("\n".join(lines))
    print("\n".join(lines))


if __name__ == "__main__":
    main()
