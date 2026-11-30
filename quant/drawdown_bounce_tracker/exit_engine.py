#!/usr/bin/env python3
"""Pure chronological exit engine for Sentimena 15-minute bar evaluation (Fase R2-A).

Single source of truth for BOTH live exit monitoring (`check_trailing_stop.py`) and
historical honest P&L restatement (`restate_honest_pnl.py`).

Design invariants (locked by docs/research/R2_PLAN_perbaikan_exit_restatement_r1b.md):
  - Pure function: NO I/O, NO network/yfinance, NO Telegram side effects.
  - Chronological single-pass: stops at the FIRST trigger (no lookahead / hindsight peak).
  - Real fill prices: exit_price is the actual bar Close (or min(Open, Close) on a
    first-bar-of-day gap-down stop-loss), never a nominal target level.
  - Frozen strategy constants (SL -3.5% / -3.0% for BOTTOM_TO_TOP; TS activation +2.0%;
    pullback 2.0% / 2.5% for BOTTOM_TO_TOP once gain >= +3.0%) — unchanged from live rules.
"""
from __future__ import annotations

from datetime import date
from typing import Any

import pandas as pd

PULLBACK_THRESHOLD: float = 0.02
BOTTOM_TO_TOP_PROFIT_PULLBACK: float = 0.025
BOTTOM_TO_TOP_PROFIT_TRIGGER: float = 0.03
TS_ACTIVATION_BUFFER: float = 0.02  # Peak >= Entry * 1.02
SL_MULT_DEFAULT: float = 0.965  # -3.5%
SL_MULT_BOTTOM_TO_TOP: float = 0.97  # -3.0%
TARGET_HOLD_DAYS: int = 10
WARN_HOLD_DAYS: int = TARGET_HOLD_DAYS - 1
TZ_WIB: str = "Asia/Jakarta"


def _normalize_bars(bars: pd.DataFrame) -> pd.DataFrame:
    """Return a chronologically sorted copy with Asia/Jakarta DatetimeIndex and canonical OHLC columns."""
    if bars is None or bars.empty:
        return pd.DataFrame(columns=["Open", "High", "Low", "Close"])

    df = bars.copy()

    # Flatten MultiIndex columns if passed directly from yfinance.
    if any(isinstance(c, tuple) for c in df.columns):
        df.columns = [c[0] if isinstance(c, tuple) else c for c in df.columns]

    # Case-insensitive column normalization to Open/High/Low/Close.
    col_map: dict[str, str] = {}
    for col in df.columns:
        low = str(col).strip().lower()
        if low == "open":
            col_map[col] = "Open"
        elif low == "high":
            col_map[col] = "High"
        elif low == "low":
            col_map[col] = "Low"
        elif low == "close":
            col_map[col] = "Close"
    if col_map:
        df = df.rename(columns=col_map)

    if not isinstance(df.index, pd.DatetimeIndex):
        df.index = pd.to_datetime(df.index)

    if df.index.tz is None:
        df.index = df.index.tz_localize(TZ_WIB)
    else:
        df.index = df.index.tz_convert(TZ_WIB)

    return df.sort_index()


def _normalize_entry_day(entry_date: str | date | pd.Timestamp) -> pd.Timestamp:
    ts = pd.Timestamp(entry_date)
    if ts.tz is None:
        ts = ts.tz_localize(TZ_WIB)
    else:
        ts = ts.tz_convert(TZ_WIB)
    return ts.normalize()


def get_sl_multiplier(strategy: str) -> float:
    return SL_MULT_BOTTOM_TO_TOP if (strategy or "GABUNGAN").upper().strip() == "BOTTOM_TO_TOP" else SL_MULT_DEFAULT


def get_pullback_threshold(strategy: str, entry_price: float, peak: float) -> float:
    strat = (strategy or "GABUNGAN").upper().strip()
    if strat == "BOTTOM_TO_TOP" and entry_price > 0:
        gain = (peak - entry_price) / entry_price
        if gain >= BOTTOM_TO_TOP_PROFIT_TRIGGER:
            return BOTTOM_TO_TOP_PROFIT_PULLBACK
    return PULLBACK_THRESHOLD


def evaluate_exit(
    bars: pd.DataFrame,
    entry_date: str | date | pd.Timestamp,
    entry_price: float,
    strategy: str = "GABUNGAN",
    max_hold_days: int | None = None,
) -> dict[str, Any] | None:
    """Evaluate exit rules chronologically on 15-minute bars strictly AFTER entry_date.

    Returns a dict describing the FIRST triggered exit, or None if no exit triggered yet.
    """
    entry_price = float(entry_price)
    if entry_price <= 0:
        return None

    df = _normalize_bars(bars)
    if df.empty:
        return None

    entry_day = _normalize_entry_day(entry_date)
    after_entry = df[df.index.normalize() > entry_day]
    if after_entry.empty:
        return None

    has_entry_day_bars = bool((df.index.normalize() == entry_day).any())
    strat = (strategy or "GABUNGAN").upper().strip()
    sl_mult = get_sl_multiplier(strat)
    sl_threshold = entry_price * sl_mult
    ts_activation_price = entry_price * (1.0 + TS_ACTIVATION_BUFFER)

    # Precompute unique trading days strictly after entry_day (in chronological order).
    normalized_dates = after_entry.index.normalize()
    unique_after_days = list(dict.fromkeys(normalized_dates))

    # If max_hold_days is specified, identify the exact timestamp of the last bar on day N.
    target_day_last_ts: pd.Timestamp | None = None
    if max_hold_days is not None and max_hold_days > 0 and len(unique_after_days) >= max_hold_days:
        nth_day = unique_after_days[max_hold_days - 1]
        target_day_last_ts = after_entry.index[normalized_dates == nth_day][-1]
        # Truncate iteration to bars on or before the Nth trading day.
        after_entry = after_entry[after_entry.index <= target_day_last_ts]

    peak = entry_price
    entry_day_bars = df[df.index.normalize() == entry_day]
    peak_ts: pd.Timestamp = (
        entry_day_bars.index[-1] if not entry_day_bars.empty else after_entry.index[0]
    )

    prev_day: pd.Timestamp | None = None
    days_after_count = 0

    for ts, row in after_entry.iterrows():
        bar_day = ts.normalize()
        is_first_bar_of_day = prev_day is None or bar_day != prev_day
        if is_first_bar_of_day:
            days_after_count += 1
            prev_day = bar_day

        o = float(row["Open"])
        h = float(row["High"])
        c = float(row["Close"])

        trading_days = days_after_count + (1 if has_entry_day_bars else 0)

        # 1) Stop loss first (conservative: loss takes priority within the same bar).
        if c <= sl_threshold:
            exit_price = min(o, c) if (is_first_bar_of_day and o <= sl_threshold) else c
            pb_thresh = get_pullback_threshold(strat, entry_price, peak)
            return {
                "result": "stop_loss",
                "exit_price": exit_price,
                "exit_at": ts,
                "peak": peak,
                "peak_ts": peak_ts,
                "pullback_pct": (peak - exit_price) / peak if peak > 0 else 0.0,
                "unrealized_pct": (exit_price - entry_price) / entry_price,
                "trading_days": trading_days,
                "holding_days": days_after_count,
                "trigger_level": round(sl_threshold, 2),
                "pullback_thresh": pb_thresh,
                "sl_price": round(sl_threshold, 2),
            }

        # 2) Update running peak from this bar's High (chronologically occurs at or before Close).
        if h > peak:
            peak = h
            peak_ts = ts

        # 3) Trailing stop (only once peak >= entry * 1.02 activation buffer).
        pb_thresh = get_pullback_threshold(strat, entry_price, peak)
        ts_level = peak * (1.0 - pb_thresh)
        if peak >= ts_activation_price and c <= ts_level:
            return {
                "result": "trailing_stop",
                "exit_price": c,
                "exit_at": ts,
                "peak": peak,
                "peak_ts": peak_ts,
                "pullback_pct": (peak - c) / peak if peak > 0 else 0.0,
                "unrealized_pct": (c - entry_price) / entry_price,
                "trading_days": trading_days,
                "holding_days": days_after_count,
                "trigger_level": round(ts_level, 2),
                "pullback_thresh": pb_thresh,
                "sl_price": round(sl_threshold, 2),
            }

        # 4) Time target (only when max_hold_days is specified and we reach the last bar of day N).
        if target_day_last_ts is not None and ts == target_day_last_ts:
            return {
                "result": "time_target",
                "exit_price": c,
                "exit_at": ts,
                "peak": peak,
                "peak_ts": peak_ts,
                "pullback_pct": (peak - c) / peak if peak > 0 else 0.0,
                "unrealized_pct": (c - entry_price) / entry_price,
                "trading_days": trading_days,
                "holding_days": days_after_count,
                "trigger_level": round(c, 2),
                "pullback_thresh": pb_thresh,
                "sl_price": round(sl_threshold, 2),
            }

    return None
