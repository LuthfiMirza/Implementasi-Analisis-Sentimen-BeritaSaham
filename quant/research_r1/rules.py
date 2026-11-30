"""Pure functions for frozen GABUNGAN indicators, triggers, entries, and daily exit engine (§5).

Matches live source of truth:
- `quant/drawdown_bounce_tracker/detect_signal.py` (GABUNGAN_SCAN_TICKERS, COMBINED_RULE_TICKERS,
  DROP_THRESHOLD=-0.05, DRAWDOWN_THRESHOLD=-0.20, entry = Close[t+1])
- `quant/drawdown_bounce_tracker/check_trailing_stop.py` (SL=-3.5%, TS_ACTIVATION=+2.0%,
  PULLBACK=2.0%, TARGET_HOLD_DAYS=10)
No I/O or DB access here.
"""
from __future__ import annotations

from dataclasses import dataclass
from typing import Iterable

import numpy as np
import pandas as pd

U1_TICKERS: list[str] = [
    "BUMI", "DEWA", "BRPT", "SMGR", "ESSA", "UNVR",
    "PTRO", "ENRG", "RAJA", "INET", "PSAB",
]

COMBINED_RULE_TICKERS: set[str] = {
    "BUMI", "DEWA", "BRPT", "ESSA", "UNVR",
    "PTRO", "ENRG", "RAJA", "PSAB",
}

# Used ONLY during calibration (§6.1) to explain live activation stagger; ignored in 2021-2025 OOS (§4).
GABUNGAN_START_DATE_BY_TICKER: dict[str, str] = {
    "PTRO": "2026-08-26",
    "ENRG": "2026-08-26",
    "RAJA": "2026-08-26",
    "INET": "2026-09-02",
    "PSAB": "2026-09-21",
}

DROP_THRESHOLD: float = -0.05
DRAWDOWN_THRESHOLD: float = -0.20
WARMUP_BARS: int = 20

DEFAULT_SL_PCT: float = 0.035
DEFAULT_TS_ACT_PCT: float = 0.02
DEFAULT_TS_PULLBACK_PCT: float = 0.02
DEFAULT_TARGET_HOLD_DAYS: int = 10


@dataclass(frozen=True)
class RawSignal:
    ticker: str
    trigger_date: str
    entry_date: str
    entry_idx: int
    entry_price: float
    signal_type: str  # "ganda" | "ret2d" | "drawdown"
    ret_2d: float
    dd_20d: float
    avg_val_20d: float
    rsi14: float = 0.0


@dataclass(frozen=True)
class ExitResult:
    exit_date: str
    exit_idx: int
    exit_price: float
    result: str  # "stop_loss" | "trailing_stop" | "time_target" | "end_of_data"
    holding_days: int
    gross_ret: float
    peak_price: float
    mfe_pct: float
    mae_pct: float


def compute_indicators(df: pd.DataFrame) -> pd.DataFrame:
    """Compute frozen indicators on a single-ticker DataFrame sorted ascending by `date`."""
    g = df.sort_values("date").reset_index(drop=True).copy()
    close = g["close"].astype(float)
    vol = g["volume"].astype(float)

    g["ret_2d"] = close / close.shift(2) - 1.0
    g["dd_20d"] = close / close.rolling(20, min_periods=20).max() - 1.0
    # Point-in-time 20-day average turnover STRICTLY BEFORE row i (i.e. i-20..i-1).
    g["turnover"] = close * vol
    g["avg_val_20d_prev"] = g["turnover"].shift(1).rolling(20, min_periods=20).mean()
    return g


def rsi14_wilder(close: pd.Series, period: int = 14) -> pd.Series:
    """Match the live Momentum RSI calculation exactly."""
    delta = close.astype(float).diff()
    gain = delta.clip(lower=0).ewm(alpha=1 / period, adjust=False).mean()
    loss = (-delta.clip(upper=0)).ewm(alpha=1 / period, adjust=False).mean()
    return 100.0 - (100.0 / (1.0 + gain / loss))


def momentum_signals(
    ticker: str,
    ticker_df: pd.DataFrame,
    trigger_start: str,
    trigger_end: str,
    threshold: float = 60.0,
    warmup_bars: int = 150,
    min_avg_val_20d: float = 0.0,
) -> list[RawSignal]:
    """Return frozen live Momentum signals: RSI14 > threshold, entered next close."""
    g = ticker_df.sort_values("date").reset_index(drop=True).copy()
    if len(g) <= warmup_bars + 1:
        return []

    close = g["close"].astype(float)
    g["rsi14"] = rsi14_wilder(close)
    g["turnover"] = close * g["volume"].astype(float)
    g["avg_val_20d_prev"] = g["turnover"].shift(1).rolling(20, min_periods=20).mean()

    signals: list[RawSignal] = []
    for index in range(warmup_bars, len(g) - 1):
        row = g.iloc[index]
        trigger_date = str(row["date"])
        if trigger_date < trigger_start or trigger_date > trigger_end:
            continue
        rsi14 = float(row["rsi14"])
        if np.isnan(rsi14) or not rsi14 > threshold:
            continue

        entry_index = index + 1
        liquidity = float(g.iloc[entry_index]["avg_val_20d_prev"])
        if min_avg_val_20d > 0 and (np.isnan(liquidity) or liquidity < min_avg_val_20d):
            continue
        entry_price = float(g.iloc[entry_index]["close"])
        if np.isnan(entry_price) or entry_price <= 0:
            continue
        signals.append(
            RawSignal(
                ticker=ticker,
                trigger_date=trigger_date,
                entry_date=str(g.iloc[entry_index]["date"]),
                entry_idx=entry_index,
                entry_price=entry_price,
                signal_type="momentum",
                ret_2d=0.0,
                dd_20d=0.0,
                avg_val_20d=0.0 if np.isnan(liquidity) else liquidity,
                rsi14=rsi14,
            )
        )
    return signals


def detect_signals_for_ticker(
    ticker: str,
    ticker_df: pd.DataFrame,
    use_drawdown_leg: bool,
    trigger_start: str,
    trigger_end: str,
    min_avg_val_20d: float = 0.0,
    drop_threshold: float = DROP_THRESHOLD,
    drawdown_threshold: float = DRAWDOWN_THRESHOLD,
) -> list[RawSignal]:
    """Detect frozen GABUNGAN signals for one ticker.

    - Ignores the first 20 trading days (indices 0..19) as warm-up (§5.1).
    - Checks trigger at close of day t (`trigger_start <= date[t] <= trigger_end`).
    - Entry is at Close of the NEXT trading day (t+1).
    - Liquidity filter (`min_avg_val_20d`) is evaluated point-in-time on the 20 trading days
      strictly preceding entry day t+1 (i.e. ending at trigger day t).
    """
    g = compute_indicators(ticker_df)
    n = len(g)
    if n <= WARMUP_BARS + 1:
        return []

    signals: list[RawSignal] = []
    dates = g["date"].tolist()
    closes = g["close"].to_numpy(dtype=float)
    ret_2ds = g["ret_2d"].to_numpy(dtype=float)
    dd_20ds = g["dd_20d"].to_numpy(dtype=float)
    avg_vals = g["avg_val_20d_prev"].to_numpy(dtype=float)

    for i in range(WARMUP_BARS, n - 1):
        t_date = dates[i]
        if t_date < trigger_start or t_date > trigger_end:
            continue

        r2 = ret_2ds[i]
        d20 = dd_20ds[i]
        if np.isnan(r2) or np.isnan(d20):
            continue

        ret2d_hit = bool(r2 <= drop_threshold)
        dd_hit = bool(use_drawdown_leg and d20 <= drawdown_threshold)
        if not (ret2d_hit or dd_hit):
            continue

        entry_idx = i + 1
        liq = avg_vals[entry_idx]
        if min_avg_val_20d > 0.0:
            if np.isnan(liq) or liq < min_avg_val_20d:
                continue

        entry_price = float(closes[entry_idx])
        if entry_price <= 0.0 or np.isnan(entry_price):
            continue

        sig_type = "ganda" if (ret2d_hit and dd_hit) else ("ret2d" if ret2d_hit else "drawdown")
        signals.append(
            RawSignal(
                ticker=ticker,
                trigger_date=t_date,
                entry_date=dates[entry_idx],
                entry_idx=entry_idx,
                entry_price=entry_price,
                signal_type=sig_type,
                ret_2d=float(r2),
                dd_20d=float(d20),
                avg_val_20d=0.0 if np.isnan(liq) else float(liq),
            )
        )

    return signals


def simulate_exit(
    ticker_df: pd.DataFrame,
    entry_idx: int,
    mode: str = "E-main",
    sl_pct: float = DEFAULT_SL_PCT,
    ts_act_pct: float = DEFAULT_TS_ACT_PCT,
    ts_pullback_pct: float = DEFAULT_TS_PULLBACK_PCT,
    target_hold_days: int = DEFAULT_TARGET_HOLD_DAYS,
    max_exit_date: str | None = None,
    sl_rule: str = "D-low",
    entry_price_override: float | None = None,
) -> ExitResult:
    """Simulate daily-bar exit starting at `entry_idx + 1` (entry day high is excluded, Fase BW).

    Modes (§5.4):
    - `E-main`: conservative intraday order (SL -> TS using prior peak -> update peak -> 10d time_target).
    - `E-notime`: same conservative order, WITHOUT 10d time_target.
    - `E-optimistic`: reversed intraday order (update peak -> TS -> SL -> 10d time_target if target_hold_days > 0).

    Daily stop-loss rules (Amandemen R1-B A2):
    - `D-low`: exit at `min(open, SL)` when `low <= SL`.
    - `D-close`: exit at `close` when `close <= SL`.
    - `D-mid`: exit at `min(open, SL * 0.99)` when `low <= SL * 0.99`.
    """
    if mode not in ("E-main", "E-notime", "E-optimistic"):
        raise ValueError(f"Unknown exit mode: {mode}")
    if sl_rule not in ("D-low", "D-close", "D-mid"):
        raise ValueError(f"Unknown sl_rule: {sl_rule}")

    g = ticker_df
    n = len(g)
    dates = g["date"].tolist()
    opens = g["open"].to_numpy(dtype=float)
    highs = g["high"].to_numpy(dtype=float)
    lows = g["low"].to_numpy(dtype=float)
    closes = g["close"].to_numpy(dtype=float)

    entry_price = float(entry_price_override) if entry_price_override is not None else float(closes[entry_idx])
    stop_level = entry_price * (1.0 - sl_pct)
    mid_stop_level = stop_level * 0.99
    ts_activation_level = entry_price * (1.0 + ts_act_pct)
    use_time_target = (mode != "E-notime") and (target_hold_days is not None and target_hold_days > 0)

    def _check_sl(op: float, lo: float, cl: float) -> float | None:
        if sl_rule == "D-low":
            if lo <= stop_level:
                return min(op, stop_level)
        elif sl_rule == "D-close":
            if cl <= stop_level:
                return cl
        elif sl_rule == "D-mid":
            if lo <= mid_stop_level:
                return min(op, mid_stop_level)
        return None

    peak = entry_price
    mfe_pct = 0.0
    mae_pct = 0.0
    last_valid_idx = entry_idx

    for d in range(entry_idx + 1, n):
        if max_exit_date is not None and dates[d] > max_exit_date:
            break
        last_valid_idx = d
        op = float(opens[d])
        hi = float(highs[d])
        lo = float(lows[d])
        cl = float(closes[d])
        hold_days = d - entry_idx

        mfe_pct = max(mfe_pct, (hi / entry_price - 1.0) * 100.0)
        mae_pct = min(mae_pct, (lo / entry_price - 1.0) * 100.0)

        if mode in ("E-main", "E-notime"):
            # 2a. Conservative: Stop Loss checked first
            sl_px = _check_sl(op, lo, cl)
            if sl_px is not None:
                return ExitResult(
                    exit_date=dates[d],
                    exit_idx=d,
                    exit_price=sl_px,
                    result="stop_loss",
                    holding_days=hold_days,
                    gross_ret=sl_px / entry_price - 1.0,
                    peak_price=peak,
                    mfe_pct=mfe_pct,
                    mae_pct=mae_pct,
                )

            # 2b. Peak candidate from day d
            peak_candidate = max(peak, hi)

            # 2c. Trailing stop evaluated against `peak` strictly BEFORE day d
            if peak >= ts_activation_level:
                ts_level = peak * (1.0 - ts_pullback_pct)
                if lo <= ts_level:
                    exit_px = min(op, ts_level)
                    return ExitResult(
                        exit_date=dates[d],
                        exit_idx=d,
                        exit_price=exit_px,
                        result="trailing_stop",
                        holding_days=hold_days,
                        gross_ret=exit_px / entry_price - 1.0,
                        peak_price=peak,
                        mfe_pct=mfe_pct,
                        mae_pct=mae_pct,
                    )

            # 2d. Update peak
            peak = peak_candidate

            # 2e. Time target at trading day 10 since entry
            if use_time_target and hold_days >= target_hold_days:
                return ExitResult(
                    exit_date=dates[d],
                    exit_idx=d,
                    exit_price=cl,
                    result="time_target",
                    holding_days=hold_days,
                    gross_ret=cl / entry_price - 1.0,
                    peak_price=peak,
                    mfe_pct=mfe_pct,
                    mae_pct=mae_pct,
                )
        else:
            # E-optimistic: peak/trailing first, then stop loss
            peak = max(peak, hi)
            if peak >= ts_activation_level:
                ts_level = peak * (1.0 - ts_pullback_pct)
                if lo <= ts_level:
                    exit_px = min(op, ts_level)
                    return ExitResult(
                        exit_date=dates[d],
                        exit_idx=d,
                        exit_price=exit_px,
                        result="trailing_stop",
                        holding_days=hold_days,
                        gross_ret=exit_px / entry_price - 1.0,
                        peak_price=peak,
                        mfe_pct=mfe_pct,
                        mae_pct=mae_pct,
                    )

            sl_px = _check_sl(op, lo, cl)
            if sl_px is not None:
                return ExitResult(
                    exit_date=dates[d],
                    exit_idx=d,
                    exit_price=sl_px,
                    result="stop_loss",
                    holding_days=hold_days,
                    gross_ret=sl_px / entry_price - 1.0,
                    peak_price=peak,
                    mfe_pct=mfe_pct,
                    mae_pct=mae_pct,
                )

            if use_time_target and hold_days >= target_hold_days:
                return ExitResult(
                    exit_date=dates[d],
                    exit_idx=d,
                    exit_price=cl,
                    result="time_target",
                    holding_days=hold_days,
                    gross_ret=cl / entry_price - 1.0,
                    peak_price=peak,
                    mfe_pct=mfe_pct,
                    mae_pct=mae_pct,
                )

    # End of data
    exit_px = float(closes[last_valid_idx])
    return ExitResult(
        exit_date=dates[last_valid_idx],
        exit_idx=last_valid_idx,
        exit_price=exit_px,
        result="end_of_data",
        holding_days=last_valid_idx - entry_idx,
        gross_ret=exit_px / entry_price - 1.0,
        peak_price=peak,
        mfe_pct=mfe_pct,
        mae_pct=mae_pct,
    )


def apply_max_concurrent_cap(
    records: list[dict],
    max_concurrent_per_ticker: int = 3,
) -> tuple[list[dict], list[dict]]:
    """Enforce live paper rule: max `max_concurrent_per_ticker` open positions per ticker (A1).

    Each record must contain `ticker`, `entry_date` (YYYY-MM-DD), and `exit_date` (YYYY-MM-DD).
    Entries happen at market close on `entry_date`; positions exiting on or before `entry_date`
    are already closed before the close-of-day entry check (matching live schedule order).
    """
    ordered = sorted(records, key=lambda r: (str(r["entry_date"]), str(r["ticker"])))
    open_exits_by_ticker: dict[str, list[str]] = {}
    accepted: list[dict] = []
    skipped: list[dict] = []

    for rec in ordered:
        tk = str(rec["ticker"])
        ed = str(rec["entry_date"])[:10]
        exd = str(rec["exit_date"])[:10]

        active = [d for d in open_exits_by_ticker.get(tk, []) if d > ed]
        if len(active) >= max_concurrent_per_ticker:
            skipped.append(rec)
        else:
            active.append(exd)
            accepted.append(rec)
        open_exits_by_ticker[tk] = active

    return accepted, skipped


def group_episodes(trades_df: pd.DataFrame, gap_calendar_days: int = 15) -> pd.DataFrame:
    """Group trades per ticker whose consecutive entry_dates are < `gap_calendar_days` apart (§6.2.4)."""
    if trades_df.empty:
        return pd.DataFrame(columns=["ticker", "episode_id", "start_date", "end_date", "n_trades", "avg_net_ret", "sum_pnl_rp"])

    df = trades_df.copy()
    df["entry_dt"] = pd.to_datetime(df["entry_date"])
    rows = []
    ep_counter = 0

    for tk, grp in df.groupby("ticker", sort=True):
        g = grp.sort_values("entry_dt").reset_index(drop=True)
        cur_indices: list[int] = []
        last_dt = None
        for idx, row in g.iterrows():
            dt = row["entry_dt"]
            if last_dt is not None and (dt - last_dt).days >= gap_calendar_days:
                ep_counter += 1
                sub = g.loc[cur_indices]
                rows.append(
                    {
                        "ticker": tk,
                        "episode_id": ep_counter,
                        "start_date": sub["entry_date"].iloc[0],
                        "end_date": sub["entry_date"].iloc[-1],
                        "n_trades": len(sub),
                        "avg_net_ret": float(sub["net_ret"].mean()),
                        "sum_pnl_rp": float(sub["pnl_rp"].sum()) if "pnl_rp" in sub.columns else 0.0,
                    }
                )
                cur_indices = []
            cur_indices.append(idx)
            last_dt = dt

        if cur_indices:
            ep_counter += 1
            sub = g.loc[cur_indices]
            rows.append(
                {
                    "ticker": tk,
                    "episode_id": ep_counter,
                    "start_date": sub["entry_date"].iloc[0],
                    "end_date": sub["entry_date"].iloc[-1],
                    "n_trades": len(sub),
                    "avg_net_ret": float(sub["net_ret"].mean()),
                    "sum_pnl_rp": float(sub["pnl_rp"].sum()) if "pnl_rp" in sub.columns else 0.0,
                }
            )

    return pd.DataFrame(rows)
