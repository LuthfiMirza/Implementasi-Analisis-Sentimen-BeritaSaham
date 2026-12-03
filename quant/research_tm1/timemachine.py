"""T5: time machine untuk satu rencana beli (rencana §7 T5 + amandemen TM1-A3).

Contoh:
  python3 quant/research_tm1/timemachine.py BUMI --stop 7 --target 10 --hari 10
Angka peluang BELUM teruji kejujurannya (itu T6). Bukan saran beli.
"""
from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))
import data as D  # noqa: E402

FEE = 0.008
SEED = 20261201
N_PATHS = 10_000
BLOCK = 5
MIN_RATIOS = 60
WINDOWS = (120, 250, 750)


def ratios(g: pd.DataFrame, asof: str | None = None) -> tuple[np.ndarray, pd.DataFrame]:
    """Rasio OHLC terhadap close hari transaksi sebelumnya; hanya data <= asof."""
    g = g[g["volume"] > 0].sort_values("date")
    if asof:
        g = g[g["date"] <= asof]
    g = g.reset_index(drop=True)
    ohlc = g[["open", "high", "low", "close"]].to_numpy(float)
    return ohlc[1:] / ohlc[:-1, 3:4], g


def block_paths(r: np.ndarray, days: int, n_paths: int, rng, block: int = BLOCK) -> np.ndarray:
    k = -(-days // block)
    starts = rng.integers(0, len(r) - block + 1, (n_paths, k))
    idx = (starts[:, :, None] + np.arange(block)).reshape(n_paths, -1)[:, :days]
    return r[idx]


def run_plan(paths: np.ndarray, stop: float, target: float, fee: float = FEE) -> dict[str, np.ndarray]:
    """paths: (jalur, hari, [o,h,l,c] rasio). Harga beli = 1. Urutan konservatif (A3.5)."""
    n, days, _ = paths.shape
    sl, tp = 1 - stop, 1 + target
    prev = np.ones(n)
    alive = np.ones(n, bool)
    gross = np.zeros(n)
    kind = np.full(n, "waktu", dtype=object)
    held = np.full(n, days)
    for d in range(days):
        o, h, low, c = (prev * paths[:, d, k] for k in range(4))
        eps = 1e-12
        rules = [(o <= sl + eps, o, "stop"), (o >= tp - eps, o, "target"),
                 (low <= sl + eps, np.full(n, sl), "stop"), (h >= tp - eps, np.full(n, tp), "target")]
        for hit, price, name in rules:
            now = alive & hit
            gross[now] = price[now] - 1
            kind[now] = name
            held[now] = d + 1
            alive &= ~now
        prev = c
    gross[alive] = prev[alive] - 1
    return {"net": gross - fee, "kind": kind, "held": held}


def summarize(res: dict) -> dict:
    net, kind = res["net"], res["kind"]
    return {"n": int(len(net)),
            "p_target": float((kind == "target").mean()), "p_stop": float((kind == "stop").mean()),
            "p_waktu": float((kind == "waktu").mean()), "p_untung": float((net > 0).mean()),
            "rata_net": float(net.mean()), "p5": float(np.percentile(net, 5)),
            "p50": float(np.percentile(net, 50)), "p95": float(np.percentile(net, 95)),
            "hari_rata": float(res["held"].mean())}


def real_events(g: pd.DataFrame, window: int, days: int, stop: float, target: float, fee: float = FEE) -> dict:
    """Rencana yang sama dipasang di close setiap hari dalam jendela (g sudah <= asof, tanpa vol 0)."""
    ohlc = g[["open", "high", "low", "close"]].to_numpy(float)
    first = max(0, len(ohlc) - 1 - window)
    entries = range(first, len(ohlc) - days)
    if not len(entries):
        return {"n": 0}
    paths = np.stack([ohlc[i + 1:i + 1 + days] / ohlc[i:i + days, 3:4] for i in entries])
    return summarize(run_plan(paths, stop, target, fee))


def simulate(g: pd.DataFrame, stop: float, target: float, days: int, window: int, asof: str | None = None,
             n_paths: int = N_PATHS, seed: int = SEED, fee: float = FEE) -> dict:
    if not (0 < stop < 1 and target > 0 and days >= 1):
        raise ValueError("stop harus 0-1, target > 0, hari >= 1")
    r, g = ratios(g, asof)
    r = r[-window:]
    if len(r) < MIN_RATIOS:
        raise ValueError(f"data hanya {len(r)} hari, minimal {MIN_RATIOS}")
    rng = np.random.default_rng(seed)
    paths = block_paths(r, days, n_paths, rng)
    closes = np.cumprod(paths[:, :, 3], axis=1)
    fan = {f"p{q}": np.percentile(closes, q, axis=0).tolist() for q in (5, 50, 95)}
    return {"asof": str(g["date"].iloc[-1]), "close_asof": float(g["close"].iloc[-1]), "jendela": window,
            "hari_data": int(len(r)), "data_kurang": bool(len(r) < window), "seed": seed,
            "simulasi": summarize(run_plan(paths, stop, target, fee)),
            "nyata": real_events(g, window, days, stop, target, fee), "kipas": fan}


def plot_fan(result: dict, ticker: str, entry: float, stop: float, target: float, path: Path) -> None:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    f = result["kipas"]
    x = np.arange(len(f["p50"]) + 1)
    line = lambda k: entry * np.r_[1.0, f[k]]
    fig, ax = plt.subplots(figsize=(8, 4.5))
    ax.fill_between(x, line("p5"), line("p95"), color="#4a7dbd", alpha=0.2, label="90% jalur")
    ax.plot(x, line("p50"), color="#4a7dbd", label="tengah")
    ax.axhline(entry * (1 + target), color="#2e7d32", ls="--", label="target")
    ax.axhline(entry * (1 - stop), color="#c0392b", ls="--", label="stop")
    ax.axhline(entry, color="#555", lw=0.8)
    ax.set_title(f"{ticker}: kipas harga (jendela {result['jendela']} hari, s/d {result['asof']})")
    ax.set_xlabel("hari bursa setelah beli")
    ax.legend(loc="upper left", fontsize=8)
    fig.tight_layout()
    fig.savefig(path, dpi=130)
    plt.close(fig)


def render(ticker: str, entry: float, stop: float, target: float, days: int, results: list[dict]) -> str:
    risk = stop + FEE
    reward = target - FEE
    out = [f"{ticker} beli {entry:g} | stop {entry * (1 - stop):.0f} (-{stop:.1%}) | target {entry * (1 + target):.0f} "
           f"(+{target:.1%}) | maks {days} hari",
           f"Setelah biaya {FEE:.1%}: untung {reward:+.1%} vs rugi {-risk:+.1%} -> impas butuh target "
           f"{risk / (risk + reward):.0%} (bila hanya kena target/stop)" if reward > 0 else
           "Target tidak menutup biaya 0,8%.",
           f"Data s/d {results[0]['asof']} | seed {results[0]['seed']} | PELUANG BELUM TERUJI (T6) | bukan saran beli", ""]
    for r in results:
        for label, s in [("simulasi", r["simulasi"]), ("kejadian nyata", r["nyata"])]:
            if not s["n"]:
                out.append(f"  {r['jendela']:>3} hr {label:14s} tidak cukup data")
                continue
            out.append(f"  {r['jendela']:>3} hr {label:14s} n={s['n']:>5} target {s['p_target']:4.0%} stop {s['p_stop']:4.0%} "
                       f"waktu {s['p_waktu']:4.0%} | untung {s['p_untung']:4.0%} rata net {s['rata_net']:+6.2%} "
                       f"(5% terburuk {s['p5']:+.1%}, 5% terbaik {s['p95']:+.1%})"
                       + ("  [data kurang]" if r["data_kurang"] and label == "simulasi" else ""))
    return "\n".join(out)


def main(argv=None) -> None:
    ap = argparse.ArgumentParser(description="Time machine satu rencana beli (riset, bukan saran beli)")
    ap.add_argument("ticker")
    ap.add_argument("--beli", type=float, help="harga beli (default: close terakhir)")
    ap.add_argument("--stop", type=float, required=True, help="stop dalam persen, mis. 7")
    ap.add_argument("--target", type=float, required=True, help="target dalam persen, mis. 10")
    ap.add_argument("--hari", type=int, default=10, help="maksimal lama tahan (hari bursa)")
    ap.add_argument("--asof", help="tanggal acuan YYYY-MM-DD (default: data beku terakhir)")
    ap.add_argument("--json", type=Path)
    ap.add_argument("--grafik", type=Path, help="PNG kipas harga (jendela 250)")
    a = ap.parse_args(argv)
    frames = D.ticker_frames()
    t = a.ticker.upper()
    if t not in frames:
        ap.error(f"saham {t} tidak ada di snapshot")
    stop, target = a.stop / 100, a.target / 100
    results = [simulate(frames[t], stop, target, a.hari, w, a.asof) for w in WINDOWS]
    entry = a.beli or results[0]["close_asof"]
    print(render(t, entry, stop, target, a.hari, results))
    if a.json:
        a.json.write_text(json.dumps({"ticker": t, "beli": entry, "stop": stop, "target": target, "hari": a.hari,
                                      "jendela": results}, indent=2))
    if a.grafik:
        plot_fan(results[1], t, entry, stop, target, a.grafik)


if __name__ == "__main__":
    main()
