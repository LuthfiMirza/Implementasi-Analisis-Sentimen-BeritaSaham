"""PRED1 T6 (P2) — 5-day volatility warning study (locked rules in PRED1_PLAN §7).

Locked rules:
- Universe per date t (strictly data <= t):
  median 20-day turnover (close * volume) >= Rp10B, close >= Rp100, >= 252 historical bars.
- Target: |close_adj(t+5) / close_adj(t) - 1| >= 5% (magnitude only, NOT direction).
  Rows with a daily jump > 35% in (t, t+5] on adj_close are excluded from labels (not hand-repaired),
  AFTER computing universe membership, features, and cross-sectional tier cuts at t.
- Two candidates ONLY:
  - A (simple rule): cross-sectional rank of atr14_pct on date t; top 20% = tinggi, bottom 40% = rendah, rest = sedang.
  - B (model): production V6A Random Forest (n_estimators=160, max_depth=8, min_samples_leaf=20,
    class_weight="balanced_subsample", random_state=42) with 15 V6A features, trained expanding
    walk-forward (purge 5 trading days), cut with the same 20% / 40% / 40% per-date shares.
- Selection: B is used ONLY if freq(tinggi, B) - freq(tinggi, A) >= 0.03 in >= 3 of 4 eval years (2023-2026).
  Otherwise A is selected.
- Pass gate: in EVERY eval year (2023, 2024, 2025, 2026):
  freq(tinggi) >= 1.5 * freq(all) AND freq(rendah) <= 0.75 * freq(all).
- Frequency number display gate: ONLY show frequency numbers if in EVERY eval year
  |freq(tinggi, year) - freq(tinggi, 2019-2022)| <= 0.05; otherwise show tier only.
"""
from __future__ import annotations

import argparse
import json
from pathlib import Path
import sys
from typing import Sequence

import numpy as np
import pandas as pd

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
    label_jump_contaminated_mask,
    load_all_tickers,
    load_ihsg,
    load_manifest,
)
from research_pred1.eval_non_official_v6a import adjust_ohlcv_df, compute_ihsg_regime_df
from train_prediction_models import (
    V2_NO_SENTIMENT_FEATURE_COLUMNS,
    build_random_forest_pipeline,
)

DEFAULT_OUTPUT_PATH = LARAVEL_ROOT / "output" / "research_pred1" / "p2_volatility_summary.json"

MIN_MEDIAN_TURNOVER_20D = 10_000_000_000.0
MIN_CLOSE_PRICE = 100.0
MIN_HISTORY_BARS = 252
BIG_MOVE_THRESHOLD = 0.05
HORIZON_BARS = 5
PURGE_TRADING_DAYS = 5
TOP_TIER_CUTOFF = 0.80  # top 20% => tinggi
LOW_TIER_CUTOFF = 0.40  # bottom 40% => rendah
B_OVER_A_MARGIN = 0.03
B_OVER_A_MIN_YEARS = 3
PASS_HIGH_MULTIPLIER = 1.5
PASS_LOW_MULTIPLIER = 0.75
FREQ_DISPLAY_TOLERANCE = 0.05
BASELINE_YEARS = (2019, 2020, 2021, 2022)
EVAL_YEARS = (2023, 2024, 2025, 2026)


def assign_tiers_from_scores(scores: pd.Series) -> pd.Series:
    """Assign cross-sectional tiers (top 20% = tinggi, bottom 40% = rendah, rest = sedang) for a single date."""
    valid = scores.dropna()
    out = pd.Series(pd.NA, index=scores.index, dtype="object")
    n = len(valid)
    if n == 0:
        return out
    pct = valid.rank(method="average", ascending=True) / float(n)
    tiers = np.where(pct > TOP_TIER_CUTOFF, "tinggi", np.where(pct <= LOW_TIER_CUTOFF, "rendah", "sedang"))
    out.loc[valid.index] = tiers
    return out


def build_ticker_p2_frame(
    ticker: str,
    raw_df: pd.DataFrame,
    ihsg_regime: pd.DataFrame,
    *,
    min_history_bars: int = MIN_HISTORY_BARS,
    min_turnover_20d: float = MIN_MEDIAN_TURNOVER_20D,
    min_close: float = MIN_CLOSE_PRICE,
    jump_threshold: float = DAILY_JUMP_THRESHOLD,
) -> tuple[pd.DataFrame, int]:
    """Build point-in-time eligible universe rows + V6A features + 5d big-move label for one ticker."""
    if raw_df.empty or len(raw_df) < min_history_bars:
        return pd.DataFrame(), 0

    frame = adjust_ohlcv_df(raw_df)
    if len(frame) < min_history_bars:
        return pd.DataFrame(), 0

    close_raw = pd.to_numeric(frame["close"], errors="coerce")
    vol = pd.to_numeric(frame["volume"], errors="coerce").fillna(0.0)
    turnover = close_raw * vol
    median_turnover_20d = turnover.rolling(20, min_periods=20).median()
    bar_count = np.arange(1, len(frame) + 1)

    eligible = (bar_count >= min_history_bars) & (close_raw >= min_close) & (median_turnover_20d >= min_turnover_20d)
    if not eligible.any():
        return pd.DataFrame(), 0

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

    frame["return_1d"] = close.div(close.shift(1)).sub(1)
    frame["return_3d"] = close.div(close.shift(3)).sub(1)
    frame["return_5d"] = close.div(close.shift(5)).sub(1)
    frame["return_20d"] = close.div(close.shift(20)).sub(1)
    frame["atr14"] = true_range.rolling(14, min_periods=14).mean()
    frame["atr_ratio"] = frame["atr14"].div(close)
    frame["atr14_pct"] = frame["atr_ratio"]
    frame["volume_ma5"] = frame["volume"].rolling(5, min_periods=5).mean()
    frame["volume_ma20"] = frame["volume"].rolling(20, min_periods=20).mean()
    frame["volume_ratio_5d"] = frame["volume_ma5"].div(frame["volume_ma20"])
    frame["volume_ratio_20d"] = frame["volume"].div(frame["volume_ma20"])
    frame["ema20"] = close.ewm(span=20, adjust=False).mean()
    frame["ema50"] = close.ewm(span=50, adjust=False).mean()
    frame["price_vs_ema20_pct"] = close.div(frame["ema20"]).sub(1)
    frame["price_vs_ema50"] = close.div(frame["ema50"]).sub(1)
    frame["rsi14"] = calculate_rsi_series(close, 14)
    frame["rsi_slope_5d"] = frame["rsi14"] - frame["rsi14"].shift(5)
    frame["volume_spike_flag"] = (frame["volume"] > (frame["volume_ma20"] * 2)).astype(float)
    frame.loc[frame.index < 19, "price_vs_ema20_pct"] = np.nan
    frame.loc[frame.index < 49, "price_vs_ema50"] = np.nan
    frame.loc[frame["volume_ma20"].isna(), "volume_spike_flag"] = np.nan

    # Label: |close_adj(t+5) / close_adj(t) - 1| >= 0.05
    future_ret_5d = (close.shift(-HORIZON_BARS) / close) - 1.0
    label_exit_date = frame["date"].shift(-HORIZON_BARS)
    jump_mask = label_jump_contaminated_mask(frame, horizon=HORIZON_BARS, threshold=jump_threshold, price_col="close_adj")
    valid_target = np.isfinite(future_ret_5d) & (~jump_mask)

    frame["big_move_5d"] = np.where(valid_target, (future_ret_5d.abs() >= BIG_MOVE_THRESHOLD).astype(float), np.nan)
    frame["future_return_5d"] = np.where(valid_target, future_ret_5d, np.nan)
    frame["label_exit_date"] = label_exit_date
    frame["jump_excluded"] = (np.isfinite(future_ret_5d) & jump_mask).astype(bool)
    frame["ticker"] = ticker
    frame["median_turnover_20d"] = median_turnover_20d
    frame["close_raw"] = close_raw

    # Replace ±inf with NaN before filtering
    for col in V2_NO_SENTIMENT_FEATURE_COLUMNS:
        if col in frame.columns:
            frame[col] = pd.to_numeric(frame[col], errors="coerce").replace([np.inf, -np.inf], np.nan)

    frame = frame.loc[eligible].rename(columns={"date": "reference_date"})
    merged = frame.merge(ihsg_regime, on="reference_date", how="left")
    keep_cols = [
        "ticker",
        "reference_date",
        "label_exit_date",
        "jump_excluded",
        "close_raw",
        "median_turnover_20d",
        "big_move_5d",
        "future_return_5d",
    ] + [c for c in V2_NO_SENTIMENT_FEATURE_COLUMNS if c != "return_5d_cross_section_rank"]
    return merged[keep_cols], int(merged["jump_excluded"].sum())


def compute_panel(
    ihsg_df: pd.DataFrame,
    ticker_frames: dict[str, pd.DataFrame],
    *,
    min_year: int = 2019,
    min_history_bars: int = MIN_HISTORY_BARS,
    min_turnover_20d: float = MIN_MEDIAN_TURNOVER_20D,
    min_close: float = MIN_CLOSE_PRICE,
) -> tuple[pd.DataFrame, dict[str, int]]:
    """Build point-in-time eligible panel with universe-level cross-section rank and Candidate A tiers."""
    ihsg_regime = compute_ihsg_regime_df(ihsg_df)

    parts: list[pd.DataFrame] = []
    for code, df in sorted(ticker_frames.items()):
        part, _ = build_ticker_p2_frame(
            code.strip().upper(),
            df,
            ihsg_regime,
            min_history_bars=min_history_bars,
            min_turnover_20d=min_turnover_20d,
            min_close=min_close,
        )
        if not part.empty:
            part = part[part["reference_date"].dt.year >= min_year]
            if not part.empty:
                parts.append(part)

    if not parts:
        return pd.DataFrame(), {"jump_excluded_rows": 0}

    panel = pd.concat(parts, ignore_index=True).sort_values(["reference_date", "ticker"]).reset_index(drop=True)
    panel["year"] = panel["reference_date"].dt.year
    jump_excluded_total = int(panel["jump_excluded"].sum())

    # Cross-sectional return_5d rank strictly within eligible universe on date t (BEFORE label drop)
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

    # Candidate A tiers strictly within eligible universe on date t (BEFORE label drop)
    panel["tier_a"] = panel.groupby("reference_date", group_keys=False)["atr14_pct"].apply(assign_tiers_from_scores)

    stats = {
        "panel_rows_eligible": int(len(panel)),
        "panel_rows_labeled": int(panel["big_move_5d"].notna().sum()),
        "panel_tickers": int(panel["ticker"].nunique()),
        "jump_excluded_rows": int(jump_excluded_total),
    }
    return panel, stats


def compute_purged_train_end(all_dates_sorted: np.ndarray, test_start: pd.Timestamp, purge_days: int = PURGE_TRADING_DAYS) -> pd.Timestamp | None:
    """Return latest trading date strictly at least `purge_days` trading days before `test_start`."""
    pos = int(np.searchsorted(all_dates_sorted, np.datetime64(test_start), side="left"))
    train_end_pos = pos - 1 - purge_days
    if train_end_pos < 0:
        return None
    return pd.Timestamp(all_dates_sorted[train_end_pos])


def score_candidate_b_walk_forward(
    panel: pd.DataFrame,
    *,
    eval_years: Sequence[int] = EVAL_YEARS,
    baseline_oos_years: Sequence[int] = (2020, 2021, 2022),
    purge_days: int = PURGE_TRADING_DAYS,
) -> tuple[pd.Series, pd.Series, list[dict[str, object]]]:
    """Train Candidate B (V6A RF) expanding walk-forward with purge=5 and assign per-date 20/40/40 tiers."""
    all_dates = np.sort(panel["reference_date"].unique())
    prob_b = pd.Series(np.nan, index=panel.index, dtype=float)
    fold_audit: list[dict[str, object]] = []

    feature_cols = list(V2_NO_SENTIMENT_FEATURE_COLUMNS)
    years_to_score = sorted(set(baseline_oos_years) | set(eval_years))

    for year in years_to_score:
        test_mask = panel["year"] == year
        if not test_mask.any():
            continue
        test_start = pd.Timestamp(panel.loc[test_mask, "reference_date"].min())
        test_end = pd.Timestamp(panel.loc[test_mask, "reference_date"].max())
        train_end = compute_purged_train_end(all_dates, test_start, purge_days=purge_days)
        if train_end is None:
            continue

        train_mask = (
            (panel["reference_date"] <= train_end)
            & panel["big_move_5d"].notna()
            & (panel["label_exit_date"] < test_start)
        )
        train_df = panel.loc[train_mask]
        if len(train_df) < 50 or train_df["big_move_5d"].nunique() < 2:
            continue

        # Verify strict purge gap in trading days
        pos_train_end = int(np.searchsorted(all_dates, np.datetime64(train_end), side="left"))
        pos_test_start = int(np.searchsorted(all_dates, np.datetime64(test_start), side="left"))
        actual_purge = pos_test_start - pos_train_end - 1
        if actual_purge < purge_days:
            raise RuntimeError(f"Purge gap violated for year {year}: {actual_purge} < {purge_days}")

        model = build_random_forest_pipeline(feature_cols, class_weight="balanced_subsample")
        model.fit(train_df[feature_cols], train_df["big_move_5d"].astype(int))

        test_df = panel.loc[test_mask]
        classes = list(model.classes_)
        pos_idx = classes.index(1)
        preds = model.predict_proba(test_df[feature_cols])[:, pos_idx]
        prob_b.loc[test_mask] = preds

        fold_audit.append(
            {
                "year": int(year),
                "train_start": str(pd.Timestamp(train_df["reference_date"].min()).date()),
                "train_end": str(train_end.date()),
                "test_start": str(test_start.date()),
                "test_end": str(test_end.date()),
                "purge_gap_trading_days": int(actual_purge),
                "train_rows": int(len(train_df)),
                "test_rows": int(len(test_df)),
            }
        )

    tmp = pd.DataFrame({"reference_date": panel["reference_date"], "prob_b": prob_b}, index=panel.index)
    tier_b = tmp.groupby("reference_date", group_keys=False)["prob_b"].apply(assign_tiers_from_scores)
    return prob_b, tier_b, fold_audit


def summarize_tier_frequencies(labeled_df: pd.DataFrame, tier_col: str) -> dict[str, object]:
    sub = labeled_df[labeled_df[tier_col].notna() & labeled_df["big_move_5d"].notna()]
    n_all = int(len(sub))
    if n_all == 0:
        return {"n_all": 0, "freq_all": None, "tinggi": None, "sedang": None, "rendah": None}

    freq_all = float(sub["big_move_5d"].mean())
    out: dict[str, object] = {
        "n_all": n_all,
        "n_dates": int(sub["reference_date"].nunique()),
        "avg_universe_per_day": round(n_all / max(1, int(sub["reference_date"].nunique())), 2),
        "freq_all": round(freq_all, 6),
    }
    for tier in ("tinggi", "sedang", "rendah"):
        t_sub = sub[sub[tier_col] == tier]
        n_t = int(len(t_sub))
        freq_t = float(t_sub["big_move_5d"].mean()) if n_t > 0 else None
        out[tier] = {
            "n": n_t,
            "share": round(n_t / n_all, 6),
            "freq": round(freq_t, 6) if freq_t is not None else None,
            "ratio_vs_all": round(freq_t / freq_all, 4) if (freq_t is not None and freq_all > 0) else None,
        }
    return out


def evaluate_p2_rules(
    yearly_a: dict[int, dict[str, object]],
    yearly_b: dict[int, dict[str, object]],
    baseline_a: dict[str, object],
    baseline_b: dict[str, object],
    eval_years: Sequence[int] = EVAL_YEARS,
) -> dict[str, object]:
    """Apply locked §7 selection, pass gate, and frequency-display rules."""
    b_beats_a_years: list[int] = []
    b_minus_a_by_year: dict[str, float | None] = {}
    for y in eval_years:
        fa = (yearly_a.get(y, {}).get("tinggi") or {}).get("freq")
        fb = (yearly_b.get(y, {}).get("tinggi") or {}).get("freq")
        if fa is not None and fb is not None:
            diff = round(float(fb) - float(fa), 6)
            b_minus_a_by_year[str(y)] = diff
            if diff >= B_OVER_A_MARGIN:
                b_beats_a_years.append(int(y))
        else:
            b_minus_a_by_year[str(y)] = None

    selected = "B" if len(b_beats_a_years) >= B_OVER_A_MIN_YEARS else "A"
    selected_yearly = yearly_b if selected == "B" else yearly_a
    selected_baseline = baseline_b if selected == "B" else baseline_a

    year_checks: dict[str, dict[str, object]] = {}
    all_years_pass = True
    all_years_within_5pp = True
    baseline_high_freq = (selected_baseline.get("tinggi") or {}).get("freq")

    for y in eval_years:
        ym = selected_yearly.get(y, {})
        f_all = ym.get("freq_all")
        f_high = (ym.get("tinggi") or {}).get("freq")
        f_low = (ym.get("rendah") or {}).get("freq")

        high_ok = (f_all is not None and f_high is not None) and (float(f_high) >= PASS_HIGH_MULTIPLIER * float(f_all))
        low_ok = (f_all is not None and f_low is not None) and (float(f_low) <= PASS_LOW_MULTIPLIER * float(f_all))
        pass_y = bool(high_ok and low_ok)
        if not pass_y:
            all_years_pass = False

        drift = None
        within_5pp = False
        if f_high is not None and baseline_high_freq is not None:
            drift = round(float(f_high) - float(baseline_high_freq), 6)
            within_5pp = abs(drift) <= (FREQ_DISPLAY_TOLERANCE + 1e-12)
        if not within_5pp:
            all_years_within_5pp = False

        year_checks[str(y)] = {
            "pass_high_1_5x": high_ok,
            "pass_low_0_75x": low_ok,
            "pass_year": pass_y,
            "high_freq_vs_baseline_diff": drift,
            "within_5pp_of_baseline": within_5pp,
        }

    return {
        "selected_candidate": selected,
        "b_beats_a_by_3pp_years": b_beats_a_years,
        "b_minus_a_high_freq_by_year": b_minus_a_by_year,
        "passed": bool(all_years_pass and len(eval_years) > 0),
        "show_frequency_numbers": bool(all_years_pass and all_years_within_5pp),
        "baseline_high_freq": baseline_high_freq,
        "year_checks": year_checks,
    }


def run_p2_study(
    ihsg_df: pd.DataFrame,
    ticker_frames: dict[str, pd.DataFrame],
    *,
    eval_years: Sequence[int] = EVAL_YEARS,
    baseline_years: Sequence[int] = BASELINE_YEARS,
    min_history_bars: int = MIN_HISTORY_BARS,
    min_turnover_20d: float = MIN_MEDIAN_TURNOVER_20D,
    min_close: float = MIN_CLOSE_PRICE,
) -> dict[str, object]:
    panel, panel_stats = compute_panel(
        ihsg_df,
        ticker_frames,
        min_year=min(baseline_years),
        min_history_bars=min_history_bars,
        min_turnover_20d=min_turnover_20d,
        min_close=min_close,
    )
    if panel.empty:
        raise RuntimeError("Empty eligible universe panel for P2 study.")

    prob_b, tier_b, fold_audit = score_candidate_b_walk_forward(
        panel,
        eval_years=eval_years,
        baseline_oos_years=tuple(y for y in baseline_years if y > min(baseline_years)),
        purge_days=PURGE_TRADING_DAYS,
    )
    panel["prob_b"] = prob_b
    panel["tier_b"] = tier_b

    labeled = panel[panel["big_move_5d"].notna()].copy()
    base_df = labeled[labeled["year"].isin(baseline_years)]

    baseline_a = summarize_tier_frequencies(base_df, "tier_a")
    baseline_b = summarize_tier_frequencies(base_df, "tier_b")

    yearly_a = {int(y): summarize_tier_frequencies(labeled[labeled["year"] == y], "tier_a") for y in eval_years}
    yearly_b = {int(y): summarize_tier_frequencies(labeled[labeled["year"] == y], "tier_b") for y in eval_years}

    decision = evaluate_p2_rules(yearly_a, yearly_b, baseline_a, baseline_b, eval_years=eval_years)

    return {
        "config": {
            "min_median_turnover_20d": min_turnover_20d,
            "min_close_price": min_close,
            "min_history_bars": min_history_bars,
            "big_move_threshold": BIG_MOVE_THRESHOLD,
            "horizon_bars": HORIZON_BARS,
            "purge_trading_days": PURGE_TRADING_DAYS,
            "tier_cutoffs": {"tinggi_gt_pct": TOP_TIER_CUTOFF, "rendah_le_pct": LOW_TIER_CUTOFF},
            "baseline_years": list(baseline_years),
            "eval_years": list(eval_years),
        },
        "panel_stats": panel_stats,
        "decision": decision,
        "candidate_a": {
            "baseline_2019_2022": baseline_a,
            "by_year": {str(y): yearly_a[y] for y in eval_years},
        },
        "candidate_b": {
            "baseline_2020_2022_oos": baseline_b,
            "by_year": {str(y): yearly_b[y] for y in eval_years},
            "walk_forward_folds": fold_audit,
        },
        "limitations": list(MANDATORY_LIMITATIONS),
    }


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Run PRED1 T6 (P2) 5-day volatility warning study.")
    parser.add_argument("--cache-dir", default=str(CACHE_DIR))
    parser.add_argument("--output", default=str(DEFAULT_OUTPUT_PATH))
    args = parser.parse_args(argv)

    cache_dir = Path(args.cache_dir)
    manifest = load_manifest(cache_dir)
    ihsg = load_ihsg(cache_dir)
    tickers = load_all_tickers(cache_dir)

    result = run_p2_study(ihsg, tickers)
    result["dataset_freeze_date"] = manifest.get("freeze_date_inclusive")
    result["dataset_sha256"] = manifest.get("dataset_sha256")

    out_path = Path(args.output)
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")

    print(
        json.dumps(
            {
                "output": str(out_path),
                "panel_stats": result["panel_stats"],
                "decision": result["decision"],
                "candidate_a_baseline": result["candidate_a"]["baseline_2019_2022"],
                "candidate_a_by_year": result["candidate_a"]["by_year"],
                "candidate_b_by_year": result["candidate_b"]["by_year"],
            },
            indent=2,
        )
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
