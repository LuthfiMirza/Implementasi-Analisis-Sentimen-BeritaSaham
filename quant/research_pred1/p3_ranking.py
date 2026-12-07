"""PRED1 T7/T8 (P3) — 20-day cross-sectional relative ranking engine & leakage tests.

LOCKED RULES (docs/research/PRED1_PLAN_perbaikan_prediksi.md §8 & §10 D2):
- Universe per date t (strictly data <= t):
  median 60-day turnover (close * volume) >= Rp5B, close >= Rp100, >= 252 historical bars.
- Label: cross-sectional percentile rank in [0, 1] of forward 20-bar return close_adj(t+20)/close_adj(t)-1
  among universe on date t. Rows whose forward 20-bar window (t, t+20] contains a daily jump > 35%
  on adj_close are excluded from labels (not hand-repaired), AFTER computing universe & features at t.
- Exact 19 features (no others):
  13 V6A features (V2_NO_SENTIMENT_FEATURE_COLUMNS minus market_regime_bullish & regime_duration,
  with return_5d_cross_section_rank computed within universe on date t)
  + return_60d, return_120d, return_250d, dist_from_high_252d, volatility_20d, log_median_turnover_60d.
- Single model (no tuning):
  HistGradientBoostingRegressor(learning_rate=0.05, max_depth=3, max_iter=300, min_samples_leaf=200, random_state=42).
- Annual expanding retraining at the start of each test year using all prior data, purge = 20 trading days.
- Dev period: 2016–2022 (hard-truncated <= 2022-12-31).
- Locked final test: Jan 2023 – freeze date (ONLY via explicit --run-final-test; NEVER run in T7!).
- Portfolio: every 20 trading days, top 10 highest-scoring stocks, equal weight; buy open(t+1), sell open(t+21).
  Skip ARA-locked stocks on t+1 (raw high == low and open > close(t)), replace with next ranked stock.
  Roundtrip fee 0.8% (0.4% buy + 0.4% sell) ONLY on replaced portion.
- Benchmarks: (a) equal-weighted universe, (b) 1,000 random 10-stock portfolios,
  (c) plain momentum (top 10 return_120d, identical rules), (d) IHSG.
- Pass gates (all 6 required on final test, net of fees):
  G1: mean excess vs (a) > 0 AND block bootstrap CI95 lower bound > 0
  G2: excess vs (a) positive in >= 3 of 4 calendar years
  G3: beats plain momentum (c): mean diff > 0 AND positive in >= 3 of 4 calendar years
  G4: percentile >= 95 vs 1,000 random portfolios
  G5: excess remains > 0 after dropping 5 best positions
  G6: max drawdown <= 35% (daily MTM equity curve)
"""
from __future__ import annotations

import argparse
import json
import math
from pathlib import Path
import sys
from typing import Sequence

import numpy as np
import pandas as pd
from sklearn.ensemble import HistGradientBoostingRegressor

HERE = Path(__file__).resolve().parent
QUANT_DIR = HERE.parent
LARAVEL_ROOT = QUANT_DIR.parent
if str(QUANT_DIR) not in sys.path:
    sys.path.insert(0, str(QUANT_DIR))

from rebuild_prediction_research_dataset_v2 import calculate_rsi_series
from research_pred1.data import (
    CACHE_DIR,
    DAILY_JUMP_THRESHOLD,
    MANDATORY_LIMITATIONS,
    detect_jump_dates,
    label_jump_contaminated_mask,
    load_all_tickers,
    load_ihsg,
    load_manifest,
)

DEFAULT_DEV_OUTPUT = LARAVEL_ROOT / "output" / "research_pred1" / "p3_dev_summary.json"
DEFAULT_FINAL_OUTPUT = LARAVEL_ROOT / "output" / "research_pred1" / "p3_final_test_summary.json"

MIN_MEDIAN_TURNOVER_60D = 5_000_000_000.0
MIN_CLOSE_PRICE = 100.0
MIN_HISTORY_BARS = 252
HORIZON_BARS = 20
PURGE_TRADING_DAYS = 20
TOP_N = 10
SIDE_FEE = 0.004  # 0.4% buy + 0.4% sell = 0.8% roundtrip on replaced portion only
N_RANDOM_PORTFOLIOS = 1000
BLOCK_BOOTSTRAP_SIZE = 3
N_BOOTSTRAP = 10_000
MAX_DRAWDOWN_LIMIT = 0.35

DEV_MAX_DATE = "2022-12-31"
DEV_YEARS = (2016, 2017, 2018, 2019, 2020, 2021, 2022)
FINAL_YEARS = (2023, 2024, 2025, 2026)

P3_V6A_13_FEATURES: tuple[str, ...] = (
    "return_1d",
    "return_3d",
    "return_5d",
    "return_20d",
    "atr14_pct",
    "atr_ratio",
    "volume_ratio_5d",
    "volume_ratio_20d",
    "price_vs_ema20_pct",
    "price_vs_ema50",
    "rsi_slope_5d",
    "return_5d_cross_section_rank",
    "volume_spike_flag",
)

P3_EXTRA_6_FEATURES: tuple[str, ...] = (
    "return_60d",
    "return_120d",
    "return_250d",
    "dist_from_high_252d",
    "volatility_20d",
    "log_median_turnover_60d",
)

P3_FEATURE_COLUMNS: tuple[str, ...] = P3_V6A_13_FEATURES + P3_EXTRA_6_FEATURES

LOCKED_MODEL_PARAMS: dict[str, object] = {
    "learning_rate": 0.05,
    "max_depth": 3,
    "max_iter": 300,
    "min_samples_leaf": 200,
    "random_state": 42,
}


def build_p3_model() -> HistGradientBoostingRegressor:
    return HistGradientBoostingRegressor(**LOCKED_MODEL_PARAMS)


def adjust_ohlcv_with_open(raw_df: pd.DataFrame, max_date: str | None = None) -> pd.DataFrame:
    """Standardize OHLCV with both raw prices (for universe & ARA check) and back-adjusted OHLC."""
    frame = raw_df.copy()
    frame["date"] = pd.to_datetime(frame["date"], errors="coerce")
    frame = frame.dropna(subset=["date"]).sort_values("date").drop_duplicates(subset=["date"], keep="last")
    if max_date is not None:
        frame = frame[frame["date"] <= pd.Timestamp(max_date)]
    frame = frame.reset_index(drop=True)
    if frame.empty:
        return frame

    open_raw = pd.to_numeric(frame["open"], errors="coerce").astype(float)
    high_raw = pd.to_numeric(frame["high"], errors="coerce").astype(float)
    low_raw = pd.to_numeric(frame["low"], errors="coerce").astype(float)
    close_raw = pd.to_numeric(frame["close"], errors="coerce").astype(float)
    adj_raw = pd.to_numeric(frame["adj_close"], errors="coerce").astype(float)
    vol = pd.to_numeric(frame["volume"], errors="coerce").fillna(0.0).astype(float)

    factor = np.where((close_raw != 0.0) & adj_raw.notna(), adj_raw / close_raw, 1.0)
    frame["open_raw"] = open_raw
    frame["high_raw"] = high_raw
    frame["low_raw"] = low_raw
    frame["close_raw"] = close_raw
    frame["volume"] = vol
    frame["open_adj"] = open_raw * factor
    frame["high_adj"] = high_raw * factor
    frame["low_adj"] = low_raw * factor
    frame["close_adj"] = adj_raw.fillna(close_raw).astype(float)
    return frame


def is_ara_locked(high_raw: float, low_raw: float, open_raw: float, prev_close_raw: float) -> bool:
    """ARA-locked on t+1 iff raw high == low and open > close(t)."""
    if not (np.isfinite(high_raw) and np.isfinite(low_raw) and np.isfinite(open_raw) and np.isfinite(prev_close_raw)):
        return False
    return bool(math.isclose(float(high_raw), float(low_raw), rel_tol=0.0, abs_tol=1e-9) and float(open_raw) > float(prev_close_raw))


def build_ticker_p3_frame(
    ticker: str,
    raw_df: pd.DataFrame,
    *,
    max_date: str | None = None,
    min_history_bars: int = MIN_HISTORY_BARS,
    min_turnover_60d: float = MIN_MEDIAN_TURNOVER_60D,
    min_close: float = MIN_CLOSE_PRICE,
    jump_threshold: float = DAILY_JUMP_THRESHOLD,
) -> tuple[pd.DataFrame, pd.DataFrame, int]:
    """Build point-in-time eligible P3 feature+label rows AND full daily adjusted price table for one ticker."""
    frame = adjust_ohlcv_with_open(raw_df, max_date=max_date)
    if frame.empty:
        return pd.DataFrame(), pd.DataFrame(), 0

    price_table = frame[["date", "open_raw", "high_raw", "low_raw", "close_raw", "open_adj", "close_adj"]].copy()
    price_table["jump_gt_35"] = detect_jump_dates(frame, threshold=jump_threshold, price_col="close_adj").to_numpy(dtype=bool)

    if len(frame) < min_history_bars:
        return pd.DataFrame(), price_table, 0

    close_raw = frame["close_raw"]
    vol = frame["volume"]
    turnover = close_raw * vol
    median_turnover_60d = turnover.rolling(60, min_periods=60).median()
    bar_count = np.arange(1, len(frame) + 1)

    eligible = (bar_count >= min_history_bars) & (close_raw >= min_close) & (median_turnover_60d >= min_turnover_60d)
    if not eligible.any():
        return pd.DataFrame(), price_table, 0

    close = frame["close_adj"]
    prev_close = close.shift(1)
    true_range = pd.concat(
        [
            frame["high_adj"] - frame["low_adj"],
            (frame["high_adj"] - prev_close).abs(),
            (frame["low_adj"] - prev_close).abs(),
        ],
        axis=1,
    ).max(axis=1)
    true_range.iloc[0] = np.nan

    # 12 of the 13 V6A features (return_5d_cross_section_rank computed cross-sectionally in build_p3_panel)
    frame["return_1d"] = close.div(close.shift(1)).sub(1)
    frame["return_3d"] = close.div(close.shift(3)).sub(1)
    frame["return_5d"] = close.div(close.shift(5)).sub(1)
    frame["return_20d"] = close.div(close.shift(20)).sub(1)
    frame["atr14"] = true_range.rolling(14, min_periods=14).mean()
    frame["atr_ratio"] = frame["atr14"].div(close)
    frame["atr14_pct"] = frame["atr_ratio"]
    frame["volume_ma5"] = vol.rolling(5, min_periods=5).mean()
    frame["volume_ma20"] = vol.rolling(20, min_periods=20).mean()
    frame["volume_ratio_5d"] = frame["volume_ma5"].div(frame["volume_ma20"])
    frame["volume_ratio_20d"] = vol.div(frame["volume_ma20"])
    frame["ema20"] = close.ewm(span=20, adjust=False).mean()
    frame["ema50"] = close.ewm(span=50, adjust=False).mean()
    frame["price_vs_ema20_pct"] = close.div(frame["ema20"]).sub(1)
    frame["price_vs_ema50"] = close.div(frame["ema50"]).sub(1)
    frame["rsi14"] = calculate_rsi_series(close, 14)
    frame["rsi_slope_5d"] = frame["rsi14"] - frame["rsi14"].shift(5)
    frame["volume_spike_flag"] = (vol > (frame["volume_ma20"] * 2)).astype(float)
    frame.loc[frame.index < 19, "price_vs_ema20_pct"] = np.nan
    frame.loc[frame.index < 49, "price_vs_ema50"] = np.nan
    frame.loc[frame["volume_ma20"].isna(), "volume_spike_flag"] = np.nan

    # 6 additional locked P3 features
    frame["return_60d"] = close.div(close.shift(60)).sub(1)
    frame["return_120d"] = close.div(close.shift(120)).sub(1)
    frame["return_250d"] = close.div(close.shift(250)).sub(1)
    rolling_high_252 = close.rolling(252, min_periods=252).max()
    frame["dist_from_high_252d"] = close.div(rolling_high_252).sub(1)
    frame["volatility_20d"] = frame["return_1d"].rolling(20, min_periods=20).std()
    frame["log_median_turnover_60d"] = np.log(median_turnover_60d.where(median_turnover_60d > 0))

    # Forward 20-bar return label on adj_close (excluding >35% daily jumps in (t, t+20])
    future_ret_20d = (close.shift(-HORIZON_BARS) / close) - 1.0
    label_exit_date = frame["date"].shift(-HORIZON_BARS)
    jump_mask = label_jump_contaminated_mask(frame, horizon=HORIZON_BARS, threshold=jump_threshold, price_col="close_adj")
    valid_target = np.isfinite(future_ret_20d) & (~jump_mask)
    jump_excluded = int((eligible & np.isfinite(future_ret_20d) & jump_mask).sum())

    frame["future_return_20d"] = np.where(valid_target, future_ret_20d, np.nan)
    frame["label_exit_date"] = label_exit_date
    frame["ticker"] = ticker

    for col in P3_FEATURE_COLUMNS:
        if col in frame.columns:
            frame[col] = pd.to_numeric(frame[col], errors="coerce").replace([np.inf, -np.inf], np.nan)

    elig = frame.loc[eligible].rename(columns={"date": "reference_date"})
    keep_cols = ["ticker", "reference_date", "label_exit_date", "close_raw", "future_return_20d"] + [
        c for c in P3_FEATURE_COLUMNS if c != "return_5d_cross_section_rank"
    ]
    return elig[keep_cols], price_table, jump_excluded


def build_p3_panel(
    ihsg_df: pd.DataFrame,
    ticker_frames: dict[str, pd.DataFrame],
    *,
    max_date: str | None = None,
    min_history_bars: int = MIN_HISTORY_BARS,
    min_turnover_60d: float = MIN_MEDIAN_TURNOVER_60D,
    min_close: float = MIN_CLOSE_PRICE,
) -> tuple[pd.DataFrame, pd.DataFrame, dict[str, pd.DataFrame], dict[str, int]]:
    """Build point-in-time eligible P3 panel, IHSG frame, daily price lookup tables, and audit stats."""
    ihsg_adj = adjust_ohlcv_with_open(ihsg_df, max_date=max_date)

    parts: list[pd.DataFrame] = []
    price_lookup: dict[str, pd.DataFrame] = {}
    jump_excluded_total = 0

    for code, df in sorted(ticker_frames.items()):
        upper = code.strip().upper()
        part, ptbl, j_excl = build_ticker_p3_frame(
            upper,
            df,
            max_date=max_date,
            min_history_bars=min_history_bars,
            min_turnover_60d=min_turnover_60d,
            min_close=min_close,
        )
        jump_excluded_total += j_excl
        if not ptbl.empty:
            price_lookup[upper] = ptbl.set_index("date")
        if not part.empty:
            parts.append(part)

    if not parts:
        return pd.DataFrame(), ihsg_adj, price_lookup, {"jump_excluded_label_rows": jump_excluded_total}

    panel = pd.concat(parts, ignore_index=True).sort_values(["reference_date", "ticker"]).reset_index(drop=True)
    panel["year"] = panel["reference_date"].dt.year

    # Feature: return_5d_cross_section_rank strictly within eligible universe on date t (BEFORE label drop)
    panel["return_5d_cross_section_rank"] = np.nan
    valid_r5 = panel["return_5d"].notna()
    if valid_r5.any():
        grp = panel.loc[valid_r5].groupby("reference_date")["return_5d"]
        ranks = grp.rank(method="average", ascending=True)
        sizes = grp.transform("count")
        panel.loc[valid_r5, "return_5d_cross_section_rank"] = np.where(
            sizes > 1,
            ((ranks - 1.0) / (sizes - 1.0)).round(6),
            0.5,
        )

    # Label: cross-sectional percentile rank of forward 20-bar return in [0, 1] among labeled eligible universe on date t
    panel["target_rank_20d"] = np.nan
    valid_y = panel["future_return_20d"].notna()
    if valid_y.any():
        grp_y = panel.loc[valid_y].groupby("reference_date")["future_return_20d"]
        ranks_y = grp_y.rank(method="average", ascending=True)
        sizes_y = grp_y.transform("count")
        panel.loc[valid_y, "target_rank_20d"] = np.where(
            sizes_y > 1,
            ((ranks_y - 1.0) / (sizes_y - 1.0)).round(6),
            0.5,
        )

    stats = {
        "panel_rows_eligible": int(len(panel)),
        "panel_rows_labeled": int(panel["target_rank_20d"].notna().sum()),
        "panel_tickers": int(panel["ticker"].nunique()),
        "jump_excluded_label_rows": int(jump_excluded_total),
        "max_panel_date": str(pd.Timestamp(panel["reference_date"].max()).date()),
        "max_ihsg_date": str(pd.Timestamp(ihsg_adj["date"].max()).date()) if not ihsg_adj.empty else None,
    }
    return panel, ihsg_adj, price_lookup, stats


def compute_purged_train_end(
    master_calendar: np.ndarray,
    test_start: pd.Timestamp,
    purge_days: int = PURGE_TRADING_DAYS,
) -> tuple[pd.Timestamp | None, int]:
    """Return latest trading date strictly >= purge_days trading days before test_start, and actual gap."""
    pos = int(np.searchsorted(master_calendar, np.datetime64(test_start), side="left"))
    train_end_pos = pos - 1 - purge_days
    if train_end_pos < 0:
        return None, 0
    actual_gap = pos - train_end_pos - 1
    return pd.Timestamp(master_calendar[train_end_pos]), int(actual_gap)


def fit_and_score_annual(
    panel: pd.DataFrame,
    master_calendar: np.ndarray,
    eval_years: Sequence[int],
    *,
    purge_days: int = PURGE_TRADING_DAYS,
    shuffle_labels_seed: int | None = None,
) -> tuple[pd.Series, list[dict[str, object]]]:
    """Train locked HistGradientBoostingRegressor expanding annually with purge=20 and score eval_years."""
    scores = pd.Series(np.nan, index=panel.index, dtype=float)
    fold_audit: list[dict[str, object]] = []
    feature_cols = list(P3_FEATURE_COLUMNS)

    for year in sorted(eval_years):
        test_mask = panel["year"] == year
        if not test_mask.any():
            continue
        test_start = pd.Timestamp(panel.loc[test_mask, "reference_date"].min())
        test_end = pd.Timestamp(panel.loc[test_mask, "reference_date"].max())
        train_end, actual_gap = compute_purged_train_end(master_calendar, test_start, purge_days=purge_days)
        if train_end is None:
            continue
        if actual_gap < purge_days:
            raise RuntimeError(f"Purge gap violated for year {year}: {actual_gap} < {purge_days}")

        train_mask = (
            (panel["reference_date"] <= train_end)
            & panel["future_return_20d"].notna()
            & (panel["label_exit_date"] < test_start)
        )
        train_df = panel.loc[train_mask].copy()
        if len(train_df) < 250:
            continue

        # Explicit leakage guard: verify every training row's date <= train_end AND train_end + purge_days < test_start
        max_train_date = pd.Timestamp(train_df["reference_date"].max())
        if max_train_date > train_end:
            raise RuntimeError(f"Training date leak for year {year}: {max_train_date} > {train_end}")
        pos_max_train = int(np.searchsorted(master_calendar, np.datetime64(max_train_date), side="left"))
        pos_test_start = int(np.searchsorted(master_calendar, np.datetime64(test_start), side="left"))
        verified_gap = pos_test_start - pos_max_train - 1
        if verified_gap < purge_days:
            raise RuntimeError(f"Verified purge gap < {purge_days} for year {year}: {verified_gap}")

        # Recompute cross-sectional target percentile rank STRICTLY within fold-eligible training rows
        # so stocks suspended across the year boundary (label_exit_date >= test_start) cannot shift ranks.
        grp_fold_y = train_df.groupby("reference_date")["future_return_20d"]
        ranks_fold_y = grp_fold_y.rank(method="average", ascending=True)
        sizes_fold_y = grp_fold_y.transform("count")
        y_train = np.where(
            sizes_fold_y > 1,
            ((ranks_fold_y - 1.0) / (sizes_fold_y - 1.0)).round(6),
            0.5,
        ).astype(float)
        if shuffle_labels_seed is not None:
            rng = np.random.default_rng(shuffle_labels_seed + int(year))
            y_train = rng.permutation(y_train)

        model = build_p3_model()
        model.fit(train_df[feature_cols], y_train)

        test_df = panel.loc[test_mask]
        preds = model.predict(test_df[feature_cols])
        scores.loc[test_mask] = preds

        fold_audit.append(
            {
                "year": int(year),
                "train_start": str(pd.Timestamp(train_df["reference_date"].min()).date()),
                "train_end": str(train_end.date()),
                "max_train_date_used": str(max_train_date.date()),
                "test_start": str(test_start.date()),
                "test_end": str(test_end.date()),
                "purge_gap_trading_days": int(verified_gap),
                "train_rows": int(len(train_df)),
                "test_rows": int(len(test_df)),
                "shuffled_labels": shuffle_labels_seed is not None,
            }
        )

    return scores, fold_audit


def build_rebalance_schedule(
    master_calendar: np.ndarray,
    eval_years: Sequence[int],
    step: int = HORIZON_BARS,
) -> list[dict[str, object]]:
    """Build non-overlapping 20-trading-day rebalance schedule strictly inside master_calendar."""
    eval_year_set = set(int(y) for y in eval_years)
    cal_ts = [pd.Timestamp(d) for d in master_calendar]
    first_idx = next((i for i, d in enumerate(cal_ts) if d.year in eval_year_set), None)
    if first_idx is None:
        return []

    schedule: list[dict[str, object]] = []
    idx = first_idx
    n = len(cal_ts)
    while idx + step + 1 < n and cal_ts[idx].year in eval_year_set:
        schedule.append(
            {
                "signal_idx": idx,
                "signal_date": cal_ts[idx],
                "entry_idx": idx + 1,
                "entry_date": cal_ts[idx + 1],
                "exit_idx": idx + step + 1,
                "exit_date": cal_ts[idx + step + 1],
                "year": int(cal_ts[idx].year),
            }
        )
        idx += step
    return schedule


def _resolve_stock_period_execution(
    ticker: str,
    signal_date: pd.Timestamp,
    entry_date: pd.Timestamp,
    exit_date: pd.Timestamp,
    price_lookup: dict[str, pd.DataFrame],
    eval_end_date: pd.Timestamp,
) -> dict[str, object]:
    """Check ARA/entry availability on t+1 and resolve exit price at t+21 (or fallback if suspended)."""
    tbl = price_lookup.get(ticker)
    if tbl is None or signal_date not in tbl.index or entry_date not in tbl.index:
        return {"tradable": False, "reason": "missing_entry"}

    sig_row = tbl.loc[signal_date]
    ent_row = tbl.loc[entry_date]
    if isinstance(sig_row, pd.DataFrame):
        sig_row = sig_row.iloc[-1]
    if isinstance(ent_row, pd.DataFrame):
        ent_row = ent_row.iloc[-1]

    open_raw = float(ent_row["open_raw"])
    high_raw = float(ent_row["high_raw"])
    low_raw = float(ent_row["low_raw"])
    prev_close_raw = float(sig_row["close_raw"])
    open_adj = float(ent_row["open_adj"])

    if not (np.isfinite(open_raw) and open_raw > 0 and np.isfinite(open_adj) and open_adj > 0):
        return {"tradable": False, "reason": "missing_entry"}

    if is_ara_locked(high_raw, low_raw, open_raw, prev_close_raw):
        return {"tradable": False, "reason": "ara_locked"}

    delayed_exit = False
    exit_price = float("nan")
    actual_exit_date = exit_date
    if exit_date in tbl.index:
        ex_row = tbl.loc[exit_date]
        if isinstance(ex_row, pd.DataFrame):
            ex_row = ex_row.iloc[-1]
        cand_open = float(ex_row["open_adj"])
        cand_close = float(ex_row["close_adj"])
        if np.isfinite(cand_open) and cand_open > 0:
            exit_price = cand_open
        elif np.isfinite(cand_close) and cand_close > 0:
            exit_price = cand_close
            delayed_exit = True

    if not (np.isfinite(exit_price) and exit_price > 0):
        delayed_exit = True
        after = tbl[(tbl.index > exit_date) & (tbl.index <= eval_end_date)]
        after_valid = after[np.isfinite(after["open_adj"]) & (after["open_adj"] > 0)]
        if not after_valid.empty:
            exit_price = float(after_valid["open_adj"].iloc[0])
            actual_exit_date = pd.Timestamp(after_valid.index[0])
        else:
            before = tbl[(tbl.index >= entry_date) & (tbl.index <= exit_date)]
            before_valid = before[np.isfinite(before["close_adj"]) & (before["close_adj"] > 0)]
            if not before_valid.empty:
                exit_price = float(before_valid["close_adj"].iloc[-1])
                actual_exit_date = pd.Timestamp(before_valid.index[-1])
            else:
                exit_price = open_adj
                actual_exit_date = entry_date

    # Audit whether this stock had any >35% single-day jump during (entry_date, actual_exit_date]
    window_jumps = tbl[(tbl.index > entry_date) & (tbl.index <= actual_exit_date)]["jump_gt_35"]
    had_jump = bool(window_jumps.any()) if not window_jumps.empty else False

    return {
        "tradable": True,
        "reason": None,
        "entry_price": open_adj,
        "exit_price": exit_price,
        "gross_return": (exit_price / open_adj) - 1.0,
        "delayed_exit": delayed_exit,
        "had_jump_gt_35": had_jump,
    }


def _compute_daily_mtm_equity(
    period_holdings: list[dict[str, object]],
    price_lookup: dict[str, pd.DataFrame],
    master_calendar: np.ndarray,
) -> tuple[list[float], float, float]:
    """Compute daily mark-to-market equity curve, daily max drawdown, and period-end max drawdown."""
    if not period_holdings:
        return [1.0], 0.0, 0.0

    cal_ts = [pd.Timestamp(d) for d in master_calendar]
    equity = 1.0
    daily_curve: list[float] = [1.0]
    period_curve: list[float] = [1.0]

    for p in period_holdings:
        held: list[dict[str, object]] = p["positions"]
        entry_idx = int(p["entry_idx"])
        exit_idx = int(p["exit_idx"])
        if not held:
            for _ in range(entry_idx, exit_idx):
                daily_curve.append(equity)
            period_curve.append(equity)
            continue

        # Deduct entry buy fee on newly bought slots at open(t+1)
        buy_fee_avg = float(np.mean([float(pos["buy_fee"]) for pos in held]))
        sell_fee_avg = float(np.mean([float(pos["sell_fee"]) for pos in held]))
        equity_after_buy = equity * (1.0 - buy_fee_avg)

        # Daily MTM across days [entry_idx .. exit_idx - 1]
        last_valid_price = {str(pos["ticker"]): float(pos["entry_price"]) for pos in held}
        for day_i in range(entry_idx, exit_idx):
            day_ts = cal_ts[day_i]
            ratios: list[float] = []
            for pos in held:
                tkr = str(pos["ticker"])
                tbl = price_lookup.get(tkr)
                entry_p = float(pos["entry_price"])
                c_adj = float("nan")
                if tbl is not None and day_ts in tbl.index:
                    row_val = tbl.loc[day_ts]["close_adj"]
                    c_adj = float(row_val.iloc[-1] if isinstance(row_val, pd.Series) else row_val)
                elif tbl is not None:
                    prev_rows = tbl[tbl.index <= day_ts]
                    prev_valid = prev_rows[np.isfinite(prev_rows["close_adj"]) & (prev_rows["close_adj"] > 0)]
                    if not prev_valid.empty:
                        c_adj = float(prev_valid["close_adj"].iloc[-1])
                if not (np.isfinite(c_adj) and c_adj > 0):
                    c_adj = last_valid_price[tkr]
                else:
                    last_valid_price[tkr] = c_adj
                ratios.append(c_adj / entry_p if entry_p > 0 else 1.0)
            daily_curve.append(equity_after_buy * float(np.mean(ratios)))

        # Realize exit at open(t+21) minus sell fee on exited slots
        gross_avg = float(np.mean([1.0 + float(pos["gross_return"]) for pos in held]))
        equity = equity_after_buy * gross_avg * (1.0 - sell_fee_avg)
        daily_curve.append(equity)
        period_curve.append(equity)

    arr_d = np.array(daily_curve, dtype=float)
    peak_d = np.maximum.accumulate(arr_d)
    max_dd_daily = float(np.min((arr_d / peak_d) - 1.0)) if len(arr_d) > 0 else 0.0

    arr_p = np.array(period_curve, dtype=float)
    peak_p = np.maximum.accumulate(arr_p)
    max_dd_period = float(np.min((arr_p / peak_p) - 1.0)) if len(arr_p) > 0 else 0.0

    return daily_curve, max_dd_daily, max_dd_period


def simulate_20d_portfolio(
    panel: pd.DataFrame,
    score_col: str,
    schedule: list[dict[str, object]],
    price_lookup: dict[str, pd.DataFrame],
    master_calendar: np.ndarray,
    *,
    top_n: int = TOP_N,
    side_fee: float = SIDE_FEE,
) -> dict[str, object]:
    """Simulate 20-day rebalanced top-N equal-weight portfolio with ARA skip & turnover-only fees."""
    if not schedule:
        return {"periods": [], "positions": [], "total_return": 0.0, "max_drawdown_daily": 0.0, "max_drawdown_period": 0.0}

    eval_end_date = pd.Timestamp(schedule[-1]["exit_date"])
    panel_by_date = {pd.Timestamp(dt): grp for dt, grp in panel.groupby("reference_date")}

    # First pass: select holdings per period
    selected_periods: list[dict[str, object]] = []
    skip_ara_total = 0
    skip_missing_entry_total = 0
    delayed_exit_total = 0
    jump_positions_total = 0

    for sched in schedule:
        sig_dt = pd.Timestamp(sched["signal_date"])
        ent_dt = pd.Timestamp(sched["entry_date"])
        ex_dt = pd.Timestamp(sched["exit_date"])
        day_df = panel_by_date.get(sig_dt)

        picked: list[dict[str, object]] = []
        if day_df is not None and not day_df.empty:
            ranked = day_df.dropna(subset=[score_col]).sort_values([score_col, "ticker"], ascending=[False, True])
            for row in ranked.itertuples(index=False):
                if len(picked) >= top_n:
                    break
                ticker = str(row.ticker)
                exec_info = _resolve_stock_period_execution(ticker, sig_dt, ent_dt, ex_dt, price_lookup, eval_end_date)
                if not exec_info["tradable"]:
                    if exec_info["reason"] == "ara_locked":
                        skip_ara_total += 1
                    else:
                        skip_missing_entry_total += 1
                    continue
                if exec_info["delayed_exit"]:
                    delayed_exit_total += 1
                if exec_info["had_jump_gt_35"]:
                    jump_positions_total += 1
                picked.append(
                    {
                        "signal_date": str(sig_dt.date()),
                        "year": int(sched["year"]),
                        "ticker": ticker,
                        "score": float(getattr(row, score_col)),
                        "entry_price": float(exec_info["entry_price"]),
                        "exit_price": float(exec_info["exit_price"]),
                        "gross_return": float(exec_info["gross_return"]),
                        "had_jump_gt_35": bool(exec_info["had_jump_gt_35"]),
                    }
                )

        selected_periods.append(
            {
                "signal_date": str(sig_dt.date()),
                "entry_date": str(ent_dt.date()),
                "exit_date": str(ex_dt.date()),
                "entry_idx": int(sched["entry_idx"]),
                "exit_idx": int(sched["exit_idx"]),
                "year": int(sched["year"]),
                "positions": picked,
            }
        )

    # Second pass: assign exact turnover-only fees (buy_fee on newly entered, sell_fee on exited/final)
    all_positions: list[dict[str, object]] = []
    period_summaries: list[dict[str, object]] = []
    n_periods = len(selected_periods)
    total_turnover_frac = 0.0

    for k, p in enumerate(selected_periods):
        prev_tickers = {pos["ticker"] for pos in selected_periods[k - 1]["positions"]} if k > 0 else set()
        next_tickers = {pos["ticker"] for pos in selected_periods[k + 1]["positions"]} if k + 1 < n_periods else set()
        positions = p["positions"]

        if not positions:
            period_summaries.append(
                {
                    "signal_date": p["signal_date"],
                    "entry_date": p["entry_date"],
                    "exit_date": p["exit_date"],
                    "year": p["year"],
                    "n_stocks": 0,
                    "gross_return": 0.0,
                    "fee": 0.0,
                    "net_return": 0.0,
                    "turnover_buy_frac": 0.0,
                    "turnover_sell_frac": 0.0,
                }
            )
            continue

        buy_fees = []
        sell_fees = []
        gross_rets = []
        net_rets = []
        for pos in positions:
            tkr = pos["ticker"]
            bf = 0.0 if tkr in prev_tickers else side_fee
            sf = 0.0 if tkr in next_tickers else side_fee
            pos["buy_fee"] = bf
            pos["sell_fee"] = sf
            pos["net_return"] = float(pos["gross_return"]) - bf - sf
            buy_fees.append(bf)
            sell_fees.append(sf)
            gross_rets.append(float(pos["gross_return"]))
            net_rets.append(float(pos["net_return"]))
            all_positions.append(pos)

        n_pos = len(positions)
        turnover_buy = sum(1 for bf in buy_fees if bf > 0) / n_pos
        turnover_sell = sum(1 for sf in sell_fees if sf > 0) / n_pos
        total_turnover_frac += (turnover_buy + turnover_sell) / 2.0

        period_summaries.append(
            {
                "signal_date": p["signal_date"],
                "entry_date": p["entry_date"],
                "exit_date": p["exit_date"],
                "year": p["year"],
                "n_stocks": n_pos,
                "gross_return": float(np.mean(gross_rets)),
                "fee": float(np.mean(buy_fees) + np.mean(sell_fees)),
                "net_return": float(np.mean(net_rets)),
                "turnover_buy_frac": round(turnover_buy, 4),
                "turnover_sell_frac": round(turnover_sell, 4),
            }
        )

    daily_curve, max_dd_daily, max_dd_period = _compute_daily_mtm_equity(selected_periods, price_lookup, master_calendar)
    total_return = float(daily_curve[-1] - 1.0) if daily_curve else 0.0
    mean_period_net = float(np.mean([p["net_return"] for p in period_summaries])) if period_summaries else 0.0

    return {
        "periods": period_summaries,
        "positions": all_positions,
        "total_return": round(total_return, 6),
        "mean_period_net_return": round(mean_period_net, 6),
        "max_drawdown_daily": round(max_dd_daily, 6),
        "max_drawdown_period": round(max_dd_period, 6),
        "avg_period_turnover": round(total_turnover_frac / max(1, n_periods), 4),
        "execution_audit": {
            "n_periods": n_periods,
            "n_positions": len(all_positions),
            "skip_ara_total": skip_ara_total,
            "skip_missing_entry_total": skip_missing_entry_total,
            "delayed_exit_total": delayed_exit_total,
            "positions_with_jump_gt_35": jump_positions_total,
        },
    }


def simulate_equal_weight_universe_and_random(
    panel: pd.DataFrame,
    schedule: list[dict[str, object]],
    price_lookup: dict[str, pd.DataFrame],
    *,
    top_n: int = TOP_N,
    side_fee: float = SIDE_FEE,
    n_random: int = N_RANDOM_PORTFOLIOS,
    seed: int = 20261207,
) -> tuple[dict[str, object], dict[str, object]]:
    """Compute Benchmark (a) equal-weighted universe AND Benchmark (b) 1,000 random 10-stock portfolios."""
    if not schedule:
        return {"periods": [], "total_return": 0.0}, {"n_portfolios": n_random, "total_returns": [], "mean_period_returns": []}

    eval_end_date = pd.Timestamp(schedule[-1]["exit_date"])
    panel_by_date = {pd.Timestamp(dt): grp for dt, grp in panel.groupby("reference_date")}

    tradable_per_period: list[tuple[list[str], np.ndarray]] = []
    ew_periods: list[dict[str, object]] = []
    ew_jump_count = 0

    for sched in schedule:
        sig_dt = pd.Timestamp(sched["signal_date"])
        ent_dt = pd.Timestamp(sched["entry_date"])
        ex_dt = pd.Timestamp(sched["exit_date"])
        day_df = panel_by_date.get(sig_dt)

        tickers_ok: list[str] = []
        rets_ok: list[float] = []
        if day_df is not None and not day_df.empty:
            for ticker in sorted(day_df["ticker"].unique()):
                info = _resolve_stock_period_execution(str(ticker), sig_dt, ent_dt, ex_dt, price_lookup, eval_end_date)
                if info["tradable"]:
                    tickers_ok.append(str(ticker))
                    rets_ok.append(float(info["gross_return"]))
                    if info["had_jump_gt_35"]:
                        ew_jump_count += 1

        arr_r = np.array(rets_ok, dtype=float)
        tradable_per_period.append((tickers_ok, arr_r))
        ew_periods.append(
            {
                "signal_date": str(sig_dt.date()),
                "year": int(sched["year"]),
                "n_universe_tradable": len(tickers_ok),
                "gross_return": float(arr_r.mean()) if len(arr_r) > 0 else 0.0,
            }
        )

    ew_eq = 1.0
    for p in ew_periods:
        ew_eq *= 1.0 + p["gross_return"]
    ew_summary = {
        "periods": ew_periods,
        "total_return": round(float(ew_eq - 1.0), 6),
        "mean_period_return": round(float(np.mean([p["gross_return"] for p in ew_periods])), 6),
        "universe_positions_with_jump_gt_35": ew_jump_count,
    }

    # Benchmark (b): 1,000 random 10-stock portfolios with identical turnover-only 0.8% fee
    rng = np.random.default_rng(seed)
    n_periods = len(tradable_per_period)
    rand_total_returns = np.zeros(n_random, dtype=float)
    rand_mean_period_returns = np.zeros(n_random, dtype=float)

    for sim_idx in range(n_random):
        picks_sets: list[set[str]] = []
        picks_gross: list[float] = []
        for tickers_ok, arr_r in tradable_per_period:
            m = len(tickers_ok)
            if m == 0:
                picks_sets.append(set())
                picks_gross.append(0.0)
                continue
            k_pick = min(top_n, m)
            chosen_idx = rng.choice(m, size=k_pick, replace=False)
            picks_sets.append({tickers_ok[i] for i in chosen_idx})
            picks_gross.append(float(arr_r[chosen_idx].mean()))

        eq = 1.0
        period_nets = []
        for k in range(n_periods):
            cur = picks_sets[k]
            if not cur:
                period_nets.append(0.0)
                continue
            prev_s = picks_sets[k - 1] if k > 0 else set()
            next_s = picks_sets[k + 1] if k + 1 < n_periods else set()
            buy_frac = len(cur - prev_s) / len(cur)
            sell_frac = len(cur - next_s) / len(cur)
            buy_fee = side_fee * buy_frac
            sell_fee = side_fee * sell_frac
            net_r = picks_gross[k] - buy_fee - sell_fee
            period_nets.append(net_r)
            eq = eq * (1.0 - buy_fee) * (1.0 + picks_gross[k]) * (1.0 - sell_fee)

        rand_total_returns[sim_idx] = eq - 1.0
        rand_mean_period_returns[sim_idx] = float(np.mean(period_nets)) if period_nets else 0.0

    random_summary = {
        "n_portfolios": int(n_random),
        "seed": int(seed),
        "median_total_return": round(float(np.median(rand_total_returns)), 6),
        "p95_total_return": round(float(np.percentile(rand_total_returns, 95)), 6),
        "median_mean_period_return": round(float(np.median(rand_mean_period_returns)), 6),
        "_total_returns_array": rand_total_returns,
        "_mean_period_returns_array": rand_mean_period_returns,
    }
    return ew_summary, random_summary


def simulate_ihsg_benchmark(ihsg_adj: pd.DataFrame, schedule: list[dict[str, object]]) -> dict[str, object]:
    if ihsg_adj.empty or not schedule:
        return {"periods": [], "total_return": 0.0, "max_drawdown_daily": 0.0}
    tbl = ihsg_adj.set_index("date")
    periods = []
    eq = 1.0
    for sched in schedule:
        ent_dt = pd.Timestamp(sched["entry_date"])
        ex_dt = pd.Timestamp(sched["exit_date"])
        if ent_dt in tbl.index and ex_dt in tbl.index:
            p0 = float(tbl.loc[ent_dt]["open_adj"])
            p1 = float(tbl.loc[ex_dt]["open_adj"])
            ret = (p1 / p0) - 1.0 if p0 > 0 else 0.0
        else:
            ret = 0.0
        eq *= 1.0 + ret
        periods.append({"signal_date": str(pd.Timestamp(sched["signal_date"]).date()), "year": int(sched["year"]), "return": round(ret, 6)})

    start_d = pd.Timestamp(schedule[0]["entry_date"])
    end_d = pd.Timestamp(schedule[-1]["exit_date"])
    daily = tbl[(tbl.index >= start_d) & (tbl.index <= end_d)]["close_adj"].to_numpy(dtype=float)
    max_dd = float(np.min((daily / np.maximum.accumulate(daily)) - 1.0)) if len(daily) > 0 else 0.0
    return {
        "periods": periods,
        "total_return": round(float(eq - 1.0), 6),
        "mean_period_return": round(float(np.mean([p["return"] for p in periods])), 6),
        "max_drawdown_daily": round(max_dd, 6),
    }


def block_bootstrap_ci95(
    values: Sequence[float],
    *,
    block_size: int = BLOCK_BOOTSTRAP_SIZE,
    n_boot: int = N_BOOTSTRAP,
    seed: int = 42,
) -> tuple[float, float]:
    """Circular block bootstrap two-sided 95% confidence interval for the mean."""
    arr = np.asarray(values, dtype=float)
    n = len(arr)
    if n == 0:
        return 0.0, 0.0
    if n == 1:
        return float(arr[0]), float(arr[0])

    b = max(1, min(block_size, n))
    n_blocks = int(math.ceil(n / b))
    rng = np.random.default_rng(seed)
    starts = rng.integers(0, n, size=(n_boot, n_blocks))
    idx = ((starts[:, :, None] + np.arange(b)[None, None, :]) % n).reshape(n_boot, -1)[:, :n]
    means = arr[idx].mean(axis=1)
    lo, hi = np.percentile(means, [2.5, 97.5])
    return round(float(lo), 6), round(float(hi), 6)


def evaluate_p3_gates(
    model_sim: dict[str, object],
    ew_sim: dict[str, object],
    mom_sim: dict[str, object],
    random_sim: dict[str, object],
    *,
    min_positive_years: int | None = None,
) -> dict[str, object]:
    """Evaluate all 6 locked P3 gates (G1–G6) after fees."""
    m_periods = model_sim["periods"]
    ew_periods = ew_sim["periods"]
    mom_periods = mom_sim["periods"]
    if not m_periods:
        return {"all_passed": False, "reason": "no_periods"}

    excess_vs_a = [float(m["net_return"]) - float(e["gross_return"]) for m, e in zip(m_periods, ew_periods)]
    diff_vs_c = [float(m["net_return"]) - float(c["net_return"]) for m, c in zip(m_periods, mom_periods)]
    years = [int(m["year"]) for m in m_periods]
    unique_years = sorted(set(years))
    req_pos_years = min_positive_years if min_positive_years is not None else max(1, math.ceil(0.75 * len(unique_years)))

    # G1: mean excess vs (a) > 0 and block bootstrap CI95 lower bound > 0
    mean_ex_a = float(np.mean(excess_vs_a))
    ci95_lo, ci95_hi = block_bootstrap_ci95(excess_vs_a)
    g1_pass = bool(mean_ex_a > 0.0 and ci95_lo > 0.0)

    # G2: excess vs (a) positive in >= req_pos_years (3/4 on final test)
    by_year_ex_a: dict[str, float] = {}
    pos_years_a = 0
    for y in unique_years:
        vals = [ex for ex, yr in zip(excess_vs_a, years) if yr == y]
        mean_y = float(np.mean(vals))
        by_year_ex_a[str(y)] = round(mean_y, 6)
        if mean_y > 0.0:
            pos_years_a += 1
    g2_pass = bool(pos_years_a >= req_pos_years)

    # G3: beat plain momentum (c): mean diff > 0 and positive in >= req_pos_years
    mean_diff_c = float(np.mean(diff_vs_c))
    by_year_diff_c: dict[str, float] = {}
    pos_years_c = 0
    for y in unique_years:
        vals = [df for df, yr in zip(diff_vs_c, years) if yr == y]
        mean_y = float(np.mean(vals))
        by_year_diff_c[str(y)] = round(mean_y, 6)
        if mean_y > 0.0:
            pos_years_c += 1
    g3_pass = bool(mean_diff_c > 0.0 and pos_years_c >= req_pos_years)

    # G4: percentile >= 95 vs 1,000 random portfolios
    rand_tot = random_sim.get("_total_returns_array")
    rand_mp = random_sim.get("_mean_period_returns_array")
    pct_total = float((rand_tot < float(model_sim["total_return"])).mean() * 100.0) if rand_tot is not None and len(rand_tot) > 0 else 0.0
    pct_mean_period = float((rand_mp < float(model_sim["mean_period_net_return"])).mean() * 100.0) if rand_mp is not None and len(rand_mp) > 0 else 0.0
    g4_pass = bool(pct_total >= 95.0)

    # G5: excess remains > 0 after dropping 5 best stock-period positions
    ew_by_date = {p["signal_date"]: float(p["gross_return"]) for p in ew_periods}
    pos_excess = np.array(
        [float(pos["net_return"]) - ew_by_date.get(str(pos["signal_date"]), 0.0) for pos in model_sim["positions"]],
        dtype=float,
    )
    if len(pos_excess) > 5:
        ex_drop_top5 = float(np.sort(pos_excess)[:-5].mean())
    else:
        ex_drop_top5 = float(pos_excess.mean()) if len(pos_excess) > 0 else 0.0
    g5_pass = bool(ex_drop_top5 > 0.0)

    # G6: daily MTM max drawdown <= 35% (i.e. >= -0.35)
    max_dd = float(model_sim["max_drawdown_daily"])
    g6_pass = bool(abs(max_dd) <= MAX_DRAWDOWN_LIMIT)

    all_passed = bool(g1_pass and g2_pass and g3_pass and g4_pass and g5_pass and g6_pass)

    return {
        "all_passed": all_passed,
        "required_positive_years": int(req_pos_years),
        "total_years": len(unique_years),
        "G1_excess_vs_ew_ci95": {
            "passed": g1_pass,
            "mean_period_excess": round(mean_ex_a, 6),
            "ci95_low": ci95_lo,
            "ci95_high": ci95_hi,
        },
        "G2_positive_years_vs_ew": {
            "passed": g2_pass,
            "positive_years": int(pos_years_a),
            "required": int(req_pos_years),
            "by_year": by_year_ex_a,
        },
        "G3_beat_plain_momentum": {
            "passed": g3_pass,
            "mean_period_diff": round(mean_diff_c, 6),
            "positive_years": int(pos_years_c),
            "required": int(req_pos_years),
            "by_year": by_year_diff_c,
        },
        "G4_random_percentile": {
            "passed": g4_pass,
            "percentile_total_return": round(pct_total, 2),
            "percentile_mean_period_return": round(pct_mean_period, 2),
            "required": 95.0,
        },
        "G5_drop_top5_positions": {
            "passed": g5_pass,
            "mean_position_excess_without_top5": round(ex_drop_top5, 6),
            "total_positions": int(len(pos_excess)),
        },
        "G6_max_drawdown_le_35pct": {
            "passed": g6_pass,
            "max_drawdown_daily": round(max_dd, 6),
            "max_drawdown_period": round(float(model_sim["max_drawdown_period"]), 6),
            "limit": -MAX_DRAWDOWN_LIMIT,
        },
    }


def run_p3_study(
    ihsg_df: pd.DataFrame,
    ticker_frames: dict[str, pd.DataFrame],
    *,
    mode: str = "dev",
    eval_years: Sequence[int] | None = None,
    n_random: int = N_RANDOM_PORTFOLIOS,
    shuffle_labels_seed: int | None = None,
) -> dict[str, object]:
    """Run P3 relative ranking evaluation in `dev` (<=2022-12-31) or `final` (2023-2026) mode."""
    if mode not in ("dev", "final"):
        raise ValueError(f"Unsupported mode: {mode}")

    if mode == "dev":
        max_date = DEV_MAX_DATE
        years = tuple(eval_years) if eval_years is not None else DEV_YEARS
        min_pos_years = None
    else:
        max_date = None
        years = tuple(eval_years) if eval_years is not None else FINAL_YEARS
        min_pos_years = 3  # exact 3 of 4 years on locked final test

    panel, ihsg_adj, price_lookup, panel_stats = build_p3_panel(ihsg_df, ticker_frames, max_date=max_date)
    if panel.empty or ihsg_adj.empty:
        raise RuntimeError("Empty panel or IHSG for P3 study.")

    master_calendar = np.sort(ihsg_adj["date"].unique())
    scores, fold_audit = fit_and_score_annual(
        panel,
        master_calendar,
        years,
        purge_days=PURGE_TRADING_DAYS,
        shuffle_labels_seed=shuffle_labels_seed,
    )
    panel["model_score"] = scores

    schedule = build_rebalance_schedule(master_calendar, years, step=HORIZON_BARS)
    model_sim = simulate_20d_portfolio(panel, "model_score", schedule, price_lookup, master_calendar)
    mom_sim = simulate_20d_portfolio(panel, "return_120d", schedule, price_lookup, master_calendar)
    ew_sim, rand_sim = simulate_equal_weight_universe_and_random(
        panel,
        schedule,
        price_lookup,
        n_random=n_random,
    )
    ihsg_sim = simulate_ihsg_benchmark(ihsg_adj, schedule)
    gates = evaluate_p3_gates(model_sim, ew_sim, mom_sim, rand_sim, min_positive_years=min_pos_years)

    rand_public = {k: v for k, v in rand_sim.items() if not k.startswith("_")}
    model_public = {k: v for k, v in model_sim.items() if k != "positions"}
    mom_public = {k: v for k, v in mom_sim.items() if k != "positions"}

    return {
        "mode": mode,
        "hard_max_date": max_date,
        "eval_years": list(years),
        "config": {
            "feature_columns": list(P3_FEATURE_COLUMNS),
            "feature_count": len(P3_FEATURE_COLUMNS),
            "model_class": "HistGradientBoostingRegressor",
            "model_params": dict(LOCKED_MODEL_PARAMS),
            "min_median_turnover_60d": MIN_MEDIAN_TURNOVER_60D,
            "min_close_price": MIN_CLOSE_PRICE,
            "min_history_bars": MIN_HISTORY_BARS,
            "horizon_bars": HORIZON_BARS,
            "purge_trading_days": PURGE_TRADING_DAYS,
            "top_n": TOP_N,
            "roundtrip_fee": SIDE_FEE * 2.0,
            "n_random_portfolios": int(n_random),
            "block_bootstrap_size": BLOCK_BOOTSTRAP_SIZE,
            "max_drawdown_limit": MAX_DRAWDOWN_LIMIT,
        },
        "panel_stats": panel_stats,
        "walk_forward_folds": fold_audit,
        "gates": gates,
        "model": model_public,
        "benchmarks": {
            "a_equal_weight_universe": ew_sim,
            "b_random_10_stock": rand_public,
            "c_plain_momentum_120d": mom_public,
            "d_ihsg": ihsg_sim,
        },
        "limitations": list(MANDATORY_LIMITATIONS),
    }


def run_dev_leakage_audit(ihsg_df: pd.DataFrame, ticker_frames: dict[str, pd.DataFrame]) -> dict[str, object]:
    """Run all 3 mandatory T7 leakage tests directly on real T4 dev data (<= 2022-12-31)."""
    # Test 1: Future mutation invariance at a mid-dev date (2020-06-15)
    sample_tickers = sorted(ticker_frames.keys())[:120]
    sub_frames = {t: ticker_frames[t] for t in sample_tickers}
    p1, _, _, _ = build_p3_panel(ihsg_df, sub_frames, max_date=DEV_MAX_DATE)
    probe_date = pd.Timestamp("2020-06-15")
    avail_dates = sorted(p1["reference_date"].unique())
    probe_date = min(avail_dates, key=lambda d: abs((pd.Timestamp(d) - probe_date).days))

    mutated = {}
    for t, df in sub_frames.items():
        m = df.copy()
        m_dates = pd.to_datetime(m["date"], errors="coerce")
        after = m_dates > probe_date
        if after.any():
            for c in ("open", "high", "low", "close", "adj_close"):
                m.loc[after, c] = pd.to_numeric(m.loc[after, c], errors="coerce") * 2.5
            m.loc[after, "volume"] = pd.to_numeric(m.loc[after, "volume"], errors="coerce") * 10.0
        mutated[t] = m
    p2, _, _, _ = build_p3_panel(ihsg_df, mutated, max_date=DEV_MAX_DATE)

    s1 = p1[p1["reference_date"] == probe_date].sort_values("ticker").reset_index(drop=True)
    s2 = p2[p2["reference_date"] == probe_date].sort_values("ticker").reset_index(drop=True)
    same_universe = s1["ticker"].tolist() == s2["ticker"].tolist()
    max_feat_diff = 0.0
    if same_universe and not s1.empty:
        for col in P3_FEATURE_COLUMNS:
            a = s1[col].to_numpy(dtype=float)
            b = s2[col].to_numpy(dtype=float)
            both_nan = np.isnan(a) & np.isnan(b)
            if not np.array_equal(np.isnan(a), np.isnan(b)):
                max_feat_diff = float("inf")
                break
            valid = ~both_nan
            if valid.any():
                max_feat_diff = max(max_feat_diff, float(np.max(np.abs(a[valid] - b[valid]))))
    test1_pass = bool(same_universe and max_feat_diff == 0.0 and len(s1) > 0)

    # Test 2: Shuffled labels placebo on full dev period (2016-2022)
    shuffled = run_p3_study(ihsg_df, ticker_frames, mode="dev", n_random=200, shuffle_labels_seed=999)
    shuf_g1 = shuffled["gates"]["G1_excess_vs_ew_ci95"]
    # Placebo passes if mean excess is near zero, CI95 lower bound <= 0, and gates do not pass
    test2_pass = bool(
        abs(float(shuf_g1["mean_period_excess"])) < 0.015
        and float(shuf_g1["ci95_low"]) <= 0.0
        and not bool(shuffled["gates"]["all_passed"])
    )

    # Test 3: Purge gap >= 20 trading days verified in every dev fold
    folds = shuffled["walk_forward_folds"]
    min_gap = min((int(f["purge_gap_trading_days"]) for f in folds), default=0)
    test3_pass = bool(len(folds) == len(DEV_YEARS) and min_gap >= PURGE_TRADING_DAYS)

    return {
        "all_leakage_tests_passed": bool(test1_pass and test2_pass and test3_pass),
        "test_1_future_mutation_invariance": {
            "passed": test1_pass,
            "probe_date": str(pd.Timestamp(probe_date).date()),
            "universe_size_at_probe": int(len(s1)),
            "same_universe": same_universe,
            "max_feature_diff": max_feat_diff,
        },
        "test_2_shuffled_labels_dev_placebo": {
            "passed": test2_pass,
            "mean_period_excess_vs_ew": shuf_g1["mean_period_excess"],
            "ci95_low": shuf_g1["ci95_low"],
            "ci95_high": shuf_g1["ci95_high"],
            "model_total_return": shuffled["model"]["total_return"],
            "gates_all_passed": shuffled["gates"]["all_passed"],
        },
        "test_3_purge_gap_every_fold": {
            "passed": test3_pass,
            "fold_count": len(folds),
            "min_purge_gap_trading_days": min_gap,
            "required_purge_trading_days": PURGE_TRADING_DAYS,
        },
    }


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="PRED1 P3 relative ranking engine (dev by default; final test locked).")
    parser.add_argument("--mode", choices=["dev", "final"], default="dev")
    parser.add_argument(
        "--run-final-test",
        action="store_true",
        help="Explicit unlock required for T8 final test (2023-2026). MUST NOT be used in T7.",
    )
    parser.add_argument("--run-leakage-audit", action="store_true", help="Also run all 3 mandatory leakage tests on dev data.")
    parser.add_argument("--cache-dir", default=str(CACHE_DIR))
    parser.add_argument("--output", default=None)
    parser.add_argument("--n-random", type=int, default=N_RANDOM_PORTFOLIOS)
    args = parser.parse_args(argv)

    if args.mode == "final" and not args.run_final_test:
        raise SystemExit("Refusing to run locked final test (2023-2026) without explicit --run-final-test flag.")

    cache_dir = Path(args.cache_dir)
    manifest = load_manifest(cache_dir)
    ihsg = load_ihsg(cache_dir)
    tickers = load_all_tickers(cache_dir)

    result = run_p3_study(ihsg, tickers, mode=args.mode, n_random=args.n_random)
    result["dataset_freeze_date"] = manifest.get("freeze_date_inclusive")
    result["dataset_sha256"] = manifest.get("dataset_sha256")

    if args.mode == "dev" and args.run_leakage_audit:
        result["leakage_audit"] = run_dev_leakage_audit(ihsg, tickers)

    out_path = Path(args.output) if args.output else (DEFAULT_FINAL_OUTPUT if args.mode == "final" else DEFAULT_DEV_OUTPUT)
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")

    summary = {
        "mode": result["mode"],
        "output": str(out_path),
        "hard_max_date": result["hard_max_date"],
        "panel_stats": result["panel_stats"],
        "gates": result["gates"],
        "model_summary": {
            "total_return": result["model"]["total_return"],
            "mean_period_net_return": result["model"]["mean_period_net_return"],
            "max_drawdown_daily": result["model"]["max_drawdown_daily"],
            "avg_period_turnover": result["model"]["avg_period_turnover"],
            "execution_audit": result["model"]["execution_audit"],
        },
        "benchmarks_summary": {
            "a_ew_total_return": result["benchmarks"]["a_equal_weight_universe"]["total_return"],
            "b_random_median_total_return": result["benchmarks"]["b_random_10_stock"]["median_total_return"],
            "c_momentum_total_return": result["benchmarks"]["c_plain_momentum_120d"]["total_return"],
            "d_ihsg_total_return": result["benchmarks"]["d_ihsg"]["total_return"],
        },
    }
    if "leakage_audit" in result:
        summary["leakage_audit"] = result["leakage_audit"]

    print(json.dumps(summary, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
