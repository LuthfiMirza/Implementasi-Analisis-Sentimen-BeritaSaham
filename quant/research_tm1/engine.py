"""Mesin uji TM1: sinyal -> trade, pembanding acak, metrik, syarat L1-L6."""
from __future__ import annotations

import numpy as np
import pandas as pd

from exits import hold_exit, trail_exit
from signals import LIQ_MIN, NO_DRAWDOWN_ASAL, STRATEGIES, WARMUP, indicators, s1

FEE = 0.008
SEED = 20261201
N_RANDOM = 200
PERIODS = {"P1": ("2021-09-02", "2023-12-29"), "P2": ("2024-01-02", "2026-12-02")}


def period_of(date: str) -> str | None:
    for name, (a, b) in PERIODS.items():
        if a <= date <= b:
            return name
    return None


def run_exit(g: pd.DataFrame, arr: dict, e: int, spec: tuple):
    if spec[0] == "hold":
        return hold_exit(arr["close"], e, spec[1])
    _, sl, pb, max_hold, wide = spec
    return trail_exit(arr["open"], arr["high"], arr["low"], arr["close"], e, sl, pb, max_hold, wide)


def arrays(g: pd.DataFrame) -> dict:
    return {k: g[k].to_numpy(dtype=float) for k in ["open", "high", "low", "close"]}


def eligibility(g: pd.DataFrame, liquid: bool, warmup: int = WARMUP) -> np.ndarray:
    ok = np.arange(len(g)) >= warmup
    if liquid:
        ok &= (g["liq"] >= LIQ_MIN).to_numpy()
    return ok


def ticker_trades(ticker: str, g: pd.DataFrame, mask: np.ndarray, spec: tuple, cooldown: int | None = None,
                  fee: float = FEE, entry_lag: int = 1) -> tuple[list[dict], int]:
    """Sinyal close t -> beli close t+1. Tanpa cooldown: 1 posisi terbuka per saham."""
    arr, dates = arrays(g), g["date"].tolist()
    out, unfinished, last_sig, free_at = [], 0, -10**9, 0
    for t in np.where(mask)[0]:
        e = t + entry_lag  # 0 hanya untuk info S4 (beli close hari sinyal)
        if cooldown:
            if t - last_sig < cooldown:
                continue
        elif e < free_at:
            continue
        if e >= len(g):
            unfinished += 1
            continue
        last_sig = t
        res = run_exit(g, arr, e, spec)
        if res is None:
            unfinished += 1
            free_at = 10**9
            continue
        x, price, why = res
        free_at = x
        gross = price / arr["close"][e] - 1
        out.append(dict(ticker=ticker, signal_date=dates[t], entry_date=dates[e], exit_date=dates[x],
                        signal_idx=int(t), entry=float(arr["close"][e]), exit=price, result=why,
                        hold=int(x - e), net=gross - fee, period=period_of(dates[t])))
    return out, unfinished


def strategy_trades(key: str, frames: dict[str, pd.DataFrame], universe: str = "luas", exit_spec: tuple | None = None,
                    fee: float = FEE, one_position: bool = False, entry_lag: int = 1,
                    need_liquid: bool = False) -> tuple[pd.DataFrame, int]:
    cfg = STRATEGIES[key]
    spec = exit_spec or cfg["exit"]
    liquid = universe == "luas"
    names = sorted(frames) if liquid else [t for t in cfg["asal"] if t in frames]
    rows, unfinished = [], 0
    for t in names:
        g = frames[t]
        if "rsi" not in g:
            g = indicators(g)
        if key == "S1" and not liquid:
            sig = s1(g, use_drawdown=t not in NO_DRAWDOWN_ASAL)
        else:
            sig = cfg["fn"](g)
        mask = sig.fillna(False).to_numpy() & eligibility(g, liquid or need_liquid)
        if cfg.get("cooldown") and len(g) < 80:  # syarat >=80 bar hanya S5/S6 (A1.4)
            continue
        cooldown = None if one_position else cfg.get("cooldown")
        r, u = ticker_trades(t, g, mask, spec, cooldown, fee, entry_lag)
        rows += r
        unfinished += u
    df = pd.DataFrame(rows)
    return (df[df.period.notna()].reset_index(drop=True) if len(df) else df), unfinished


def random_benchmark(trades: pd.DataFrame, frames: dict[str, pd.DataFrame], spec: tuple, liquid: bool,
                     fee: float = FEE, n: int = N_RANDOM, seed: int = SEED) -> np.ndarray:
    """Untuk tiap trade: rata-rata net n entry acak di saham & periode yang sama, exit sama."""
    rng = np.random.default_rng(seed)
    pools: dict[tuple, np.ndarray] = {}
    for t in sorted(trades.ticker.unique()):
        g = frames[t] if "rsi" in frames[t] else indicators(frames[t])
        arr, dates = arrays(g), g["date"].tolist()
        per = {p: [] for p in PERIODS}
        for i in np.where(eligibility(g, liquid))[0]:
            p = period_of(dates[i])
            if p is None or i + 1 >= len(g):
                continue
            res = run_exit(g, arr, i + 1, spec)
            if res is not None:
                per[p].append(res[1] / arr["close"][i + 1] - 1 - fee)
        for p, v in per.items():
            pools[(t, p)] = np.array(v)
    return np.array([rng.choice(pools[(r.ticker, r.period)], n).mean() for r in trades.itertuples()])


def profit_factor(net: np.ndarray) -> float:
    loss = -net[net <= 0].sum()
    return float(net[net > 0].sum() / loss) if loss > 0 else float("inf")


def metrics(trades: pd.DataFrame, rand: np.ndarray | None = None, seed: int = SEED, n_boot: int = 10_000) -> dict:
    if not len(trades):
        return {"n": 0}
    net = trades["net"].to_numpy()
    m = dict(n=len(trades), avg=float(net.mean()), median=float(np.median(net)), win=float((net > 0).mean()),
             pf=profit_factor(net), hold=float(trades.hold.mean()), tickers=int(trades.ticker.nunique()),
             avg_tanpa_top5=float(np.sort(net)[:-5].mean()) if len(net) > 5 else float("nan"),
             avg_per_tanggal=float(trades.groupby("signal_date").net.mean().mean()))
    for p in PERIODS:
        s = trades.period == p
        m[f"n_{p}"] = int(s.sum())
        m[f"avg_{p}"] = float(net[s].mean()) if s.any() else float("nan")
    if rand is not None:
        diff = net - rand
        rng = np.random.default_rng(seed)
        boot = np.array([diff[rng.integers(0, len(diff), len(diff))].mean() for _ in range(n_boot)])
        m.update(acak=float(rand.mean()), selisih=float(diff.mean()),
                 ci99_low=float(np.percentile(boot, 0.5)), ci99_high=float(np.percentile(boot, 99.5)))
        for p in PERIODS:
            s = (trades.period == p).to_numpy()
            m[f"selisih_{p}"] = float(diff[s].mean()) if s.any() else float("nan")
    return m


def gates(m: dict) -> dict:
    """Syarat L1-L6 (§6)."""
    if m.get("n", 0) == 0:
        return {k: False for k in ["L1", "L2", "L3", "L4", "L5", "L6"]} | {"vonis": "TIDAK LAYAK"}
    g = {
        "L1": m["n"] >= 100 and m["n_P1"] >= 30 and m["n_P2"] >= 30,
        "L2": m["avg_P1"] > 0 and m["avg_P2"] > 0,
        "L3": m["pf"] >= 1.3,
        "L4": m.get("ci99_low", -1) > 0 and m.get("selisih_P1", -1) > 0 and m.get("selisih_P2", -1) > 0,
        "L5": m["avg_tanpa_top5"] > 0,
        "L6": m["avg_per_tanggal"] > 0,
    }
    g = {k: bool(v) for k, v in g.items()}
    if all(g.values()):
        verdict = "KANDIDAT UJI MAJU"
    elif g["L1"] and g["L2"] and g["L3"]:
        verdict = "LEMAH"
    else:
        verdict = "TIDAK LAYAK"
    return g | {"vonis": verdict}
