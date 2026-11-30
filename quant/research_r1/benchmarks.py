"""Benchmarks for R1-B (§6.3 & A4): Buy-and-Hold, IHSG, and 200x Random Entry with 10,000x Bootstrap CI95."""
from __future__ import annotations

from typing import Any

import numpy as np
import pandas as pd

from rules import WARMUP_BARS, simulate_exit

DEFAULT_SEED = 20261201
N_RANDOM_PER_TRADE = 200
N_BOOTSTRAP = 10_000


def compute_ihsg_benchmark(
    ihsg_df: pd.DataFrame,
    start_date: str = "2021-09-02",
    end_date: str = "2025-11-28",
) -> dict[str, Any]:
    """Compute IHSG total return, CAGR, max drawdown, and annual returns over the exact OOS window."""
    df = ihsg_df[(ihsg_df["date"] >= start_date) & (ihsg_df["date"] <= end_date)].sort_values("date").reset_index(drop=True)
    if df.empty:
        raise ValueError(f"IHSG has no rows in {start_date}..{end_date}")

    closes = df["close"].to_numpy(dtype=float)
    dates = pd.to_datetime(df["date"])
    start_px = float(closes[0])
    end_px = float(closes[-1])
    total_ret_pct = (end_px / start_px - 1.0) * 100.0

    days_span = max(1, (dates.iloc[-1] - dates.iloc[0]).days)
    years_span = days_span / 365.25
    cagr_pct = ((end_px / start_px) ** (1.0 / years_span) - 1.0) * 100.0

    peak = np.maximum.accumulate(closes)
    max_dd_pct = float((closes / peak - 1.0).min()) * 100.0

    df_yr = df.copy()
    df_yr["year"] = df_yr["date"].str.slice(0, 4)
    annual: dict[str, dict[str, Any]] = {}
    prev_close = start_px
    for yr, grp in df_yr.groupby("year", sort=True):
        yr_end = float(grp["close"].iloc[-1])
        annual[yr] = {
            "start_close": round(prev_close, 2),
            "end_close": round(yr_end, 2),
            "return_pct": round((yr_end / prev_close - 1.0) * 100.0, 2),
        }
        prev_close = yr_end

    return {
        "start_date": str(df["date"].iloc[0]),
        "end_date": str(df["date"].iloc[-1]),
        "start_close": round(start_px, 2),
        "end_close": round(end_px, 2),
        "total_return_pct": round(total_ret_pct, 2),
        "cagr_pct": round(cagr_pct, 2),
        "max_dd_pct": round(max_dd_pct, 2),
        "annual_returns": annual,
        "series": df[["date", "close"]].copy(),
    }


def compute_buy_and_hold_and_ihsg_windows(
    trades_df: pd.DataFrame,
    ticker_dfs: dict[str, pd.DataFrame],
    ihsg_df: pd.DataFrame,
    round_trip_cost: float = 0.008,
    fixed_hold_days: int = 10,
) -> dict[str, Any]:
    """Compute per-trade Buy-and-Hold (same window & fixed 10d) and same-window IHSG returns."""
    if trades_df.empty:
        return {
            "n_trades": 0,
            "bh_same_window_avg_net_pct": 0.0,
            "bh_same_window_median_net_pct": 0.0,
            "bh_fixed_10d_avg_net_pct": 0.0,
            "bh_fixed_10d_median_net_pct": 0.0,
            "ihsg_same_window_avg_pct": 0.0,
        }

    date_idx_maps = {
        tk: {d: i for i, d in enumerate(g["date"].tolist())}
        for tk, g in ticker_dfs.items()
    }
    ihsg_sorted = ihsg_df.sort_values("date").reset_index(drop=True)
    ihsg_dates = ihsg_sorted["date"].tolist()
    ihsg_closes = ihsg_sorted["close"].to_numpy(dtype=float)

    def _ihsg_close_on_or_before(dt: str) -> float | None:
        pos = np.searchsorted(ihsg_dates, dt, side="right") - 1
        if pos < 0:
            return None
        return float(ihsg_closes[pos])

    bh_same_list = []
    bh_10d_list = []
    ihsg_win_list = []

    for r in trades_df.itertuples(index=False):
        tk = r.ticker
        g = ticker_dfs[tk]
        dmap = date_idx_maps[tk]
        e_idx = dmap.get(r.entry_date)
        x_idx = dmap.get(r.exit_date)
        if e_idx is None or x_idx is None:
            continue
        e_px = float(g.loc[e_idx, "close"])
        x_px = float(g.loc[x_idx, "close"])
        bh_same_list.append(((x_px / e_px) - 1.0 - round_trip_cost) * 100.0)

        idx10 = min(e_idx + fixed_hold_days, len(g) - 1)
        px10 = float(g.loc[idx10, "close"])
        bh_10d_list.append(((px10 / e_px) - 1.0 - round_trip_cost) * 100.0)

        ih_e = _ihsg_close_on_or_before(r.entry_date)
        ih_x = _ihsg_close_on_or_before(r.exit_date)
        if ih_e and ih_x and ih_e > 0:
            ihsg_win_list.append((ih_x / ih_e - 1.0) * 100.0)

    return {
        "n_trades": len(bh_same_list),
        "bh_same_window_avg_net_pct": round(float(np.mean(bh_same_list)), 3) if bh_same_list else 0.0,
        "bh_same_window_median_net_pct": round(float(np.median(bh_same_list)), 3) if bh_same_list else 0.0,
        "bh_same_window_wr_pct": round(float((np.array(bh_same_list) > 0).mean() * 100.0), 1) if bh_same_list else 0.0,
        "bh_fixed_10d_avg_net_pct": round(float(np.mean(bh_10d_list)), 3) if bh_10d_list else 0.0,
        "bh_fixed_10d_median_net_pct": round(float(np.median(bh_10d_list)), 3) if bh_10d_list else 0.0,
        "bh_fixed_10d_wr_pct": round(float((np.array(bh_10d_list) > 0).mean() * 100.0), 1) if bh_10d_list else 0.0,
        "ihsg_same_window_avg_pct": round(float(np.mean(ihsg_win_list)), 3) if ihsg_win_list else 0.0,
        "ihsg_same_window_median_pct": round(float(np.median(ihsg_win_list)), 3) if ihsg_win_list else 0.0,
    }


def compute_random_entry_benchmark(
    trades_df: pd.DataFrame,
    ticker_dfs: dict[str, pd.DataFrame],
    sl_rule: str,
    exit_mode: str = "E-main",
    round_trip_cost: float = 0.008,
    start_date: str = "2021-09-02",
    end_date: str = "2025-11-28",
    max_exit_date: str = "2025-12-30",
    n_random: int = N_RANDOM_PER_TRADE,
    n_bootstrap: int = N_BOOTSTRAP,
    seed: int = DEFAULT_SEED,
) -> dict[str, Any]:
    """§6.3 Random-entry control for H3:
    For each taken trade, draw `n_random=200` random entry dates in the SAME ticker and SAME year,
    run the EXACT SAME exit engine & round-trip cost, and compute 10,000-resample bootstrap CI95
    for `mean(GABUNGAN) - mean(random)`.
    """
    if trades_df.empty:
        return {
            "n_trades": 0,
            "n_random_per_trade": n_random,
            "n_bootstrap": n_bootstrap,
            "seed": seed,
            "gabungan_avg_net_pct": 0.0,
            "random_avg_net_pct": 0.0,
            "diff_pp": 0.0,
            "bootstrap_ci95_low_pp": 0.0,
            "bootstrap_ci95_high_pp": 0.0,
            "p_value_one_sided": 1.0,
        }

    rng = np.random.default_rng(seed)

    # Precompute eligible entry indices per (ticker, year) and cache simulate_exit results!
    eligible_indices: dict[tuple[str, str], np.ndarray] = {}
    exit_cache: dict[tuple[str, int], float] = {}

    needed_pairs = set(zip(trades_df["ticker"].tolist(), trades_df["entry_date"].str.slice(0, 4).tolist()))
    for tk, yr in sorted(needed_pairs):
        g = ticker_dfs[tk]
        dates = g["date"].tolist()
        n = len(g)
        idxs = [
            i
            for i in range(WARMUP_BARS + 1, n - 1)
            if dates[i][:4] == yr and start_date <= dates[i] <= end_date
        ]
        if not idxs:
            # Fallback to any valid index in the full OOS window for that ticker
            idxs = [
                i
                for i in range(WARMUP_BARS + 1, n - 1)
                if start_date <= dates[i] <= end_date
            ]
        eligible_indices[(tk, yr)] = np.array(idxs, dtype=int)

    def _get_net_ret_pct(tk: str, idx: int) -> float:
        key = (tk, idx)
        if key not in exit_cache:
            ex = simulate_exit(
                ticker_dfs[tk],
                idx,
                mode=exit_mode,
                sl_rule=sl_rule,
                target_hold_days=10,
                max_exit_date=max_exit_date,
            )
            exit_cache[key] = (ex.gross_ret - round_trip_cost) * 100.0
        return exit_cache[key]

    gab_rets = trades_df["net_ret"].to_numpy(dtype=float) * 100.0
    per_trade_rand_means = np.empty(len(trades_df), dtype=float)
    per_trade_rand_wins = np.empty(len(trades_df), dtype=float)
    all_rand_draws = np.empty((len(trades_df), n_random), dtype=float)

    for i, r in enumerate(trades_df.itertuples(index=False)):
        tk = r.ticker
        yr = str(r.entry_date)[:4]
        pool = eligible_indices[(tk, yr)]
        chosen = rng.choice(pool, size=n_random, replace=True)
        rets = np.array([_get_net_ret_pct(tk, int(ix)) for ix in chosen], dtype=float)
        all_rand_draws[i, :] = rets
        per_trade_rand_means[i] = float(rets.mean())
        per_trade_rand_wins[i] = float((rets > 0).mean() * 100.0)

    # Paired per-trade difference: d_i = gabungan_i - E[random_i | same ticker, same year]
    paired_diffs = gab_rets - per_trade_rand_means
    gab_mean = float(gab_rets.mean())
    rand_mean = float(per_trade_rand_means.mean())
    diff_pp = gab_mean - rand_mean

    # 10,000-resample paired bootstrap of mean(d_i)
    n_t = len(paired_diffs)
    boot_idx = rng.integers(0, n_t, size=(n_bootstrap, n_t))
    boot_means = paired_diffs[boot_idx].mean(axis=1)
    ci_low, ci_high = np.percentile(boot_means, [2.5, 97.5])
    p_one_sided = float((boot_means <= 0.0).mean())

    # Also compute pooled random win rate & PF
    flat_rand = all_rand_draws.ravel()
    rand_gp = float(flat_rand[flat_rand > 0].sum())
    rand_gl = float(abs(flat_rand[flat_rand <= 0].sum()))
    rand_pf = rand_gp / rand_gl if rand_gl > 0 else 0.0

    return {
        "n_trades": n_t,
        "n_random_per_trade": n_random,
        "total_random_draws": int(flat_rand.size),
        "n_bootstrap": n_bootstrap,
        "seed": seed,
        "gabungan_avg_net_pct": round(gab_mean, 3),
        "gabungan_median_net_pct": round(float(np.median(gab_rets)), 3),
        "random_avg_net_pct": round(rand_mean, 3),
        "random_median_net_pct": round(float(np.median(flat_rand)), 3),
        "random_wr_pct": round(float((flat_rand > 0).mean() * 100.0), 2),
        "random_pf": round(rand_pf, 2),
        "diff_pp": round(diff_pp, 3),
        "bootstrap_ci95_low_pp": round(float(ci_low), 3),
        "bootstrap_ci95_high_pp": round(float(ci_high), 3),
        "p_value_one_sided": round(p_one_sided, 4),
    }
