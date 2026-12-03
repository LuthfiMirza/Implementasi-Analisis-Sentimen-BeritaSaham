"""T4: profil risiko dari urutan trade (rencana §7 T4 + amandemen TM1-A2)."""
from __future__ import annotations

import numpy as np

CAPITAL = 18_000_000.0
FRACTION = 0.25
LOT = 100
SEED = 20261201
N_SIM = 10_000


def order_matrix(n: int, horizon: int, replace: bool, n_sim: int, rng) -> np.ndarray:
    dtype = np.int16 if n < 32_000 else np.int32
    if replace:
        return rng.integers(0, n, (n_sim, horizon)).astype(dtype)
    return rng.permuted(np.tile(np.arange(n, dtype=dtype), (n_sim, 1)), axis=1)[:, :horizon]


def paths(idx: np.ndarray, net: np.ndarray, entry: np.ndarray | None, fraction: float = FRACTION) -> dict:
    """Jalankan semua simulasi serentak. entry=None -> tanpa lot, seluruh ekuitas ikut return (S7)."""
    n_sim = len(idx)
    eq = np.full(n_sim, CAPITAL)
    peak, low = eq.copy(), eq.copy()
    dd = np.zeros(n_sim)
    streak, worst = np.zeros(n_sim, int), np.zeros(n_sim, int)
    for h in range(idx.shape[1]):
        j = idx[:, h]
        r = net[j]
        if entry is None:
            done = np.ones(n_sim, bool)
            eq = eq * (1 + r)
            loss = r < 0
        else:
            px = entry[j]
            shares = np.floor(fraction * eq / (px * LOT)) * LOT
            done = shares > 0
            eq = eq + shares * px * r
            loss = r <= 0
        streak = np.where(done, np.where(loss, streak + 1, 0), streak)
        worst = np.maximum(worst, streak)
        peak = np.maximum(peak, eq)
        low = np.minimum(low, eq)
        dd = np.minimum(dd, eq / peak - 1)
    return {"final": eq, "max_dd": dd, "streak": worst, "low": low}


def describe(p: dict) -> dict:
    q = lambda a, x: float(np.percentile(a, x))
    return {"akhir_median": q(p["final"], 50), "akhir_p5": q(p["final"], 5), "akhir_p95": q(p["final"], 95),
            "peluang_rugi": float((p["final"] < CAPITAL).mean()),
            "dd_median": q(p["max_dd"], 50), "dd_p95": q(p["max_dd"], 5),  # p95 = 5% jalur terburuk
            "beruntun_median": q(p["streak"], 50), "beruntun_p95": q(p["streak"], 95),
            "peluang_pernah_di_bawah_50": float((p["low"] < CAPITAL / 2).mean())}


def trade_profile(net: np.ndarray, entry: np.ndarray, n_sim: int = N_SIM, seed: int = SEED) -> dict:
    rng = np.random.default_rng(seed)
    a = describe(paths(order_matrix(len(net), len(net), False, n_sim, rng), net, entry))
    b = describe(paths(order_matrix(len(net), 100, True, n_sim, rng), net, entry))
    return {"n_trade": len(net), "A_semua_trade": a, "B_100_trade": b}


def block_matrix(n: int, horizon: int, block: int, n_sim: int, rng) -> np.ndarray:
    k = -(-horizon // block)
    starts = rng.integers(0, n, (n_sim, k))
    return ((starts[:, :, None] + np.arange(block)) % n).reshape(n_sim, -1)[:, :horizon]


def monthly_profile(returns: np.ndarray, n_sim: int = N_SIM, seed: int = SEED) -> dict:
    rng = np.random.default_rng(seed)
    n = len(returns)
    out = {"n_bulan": n}
    for name, h in [("A_semua_bulan", n), ("B_12_bulan", 12)]:
        out[name] = describe(paths(block_matrix(n, h, 3, n_sim, rng), returns, None))
    return out
