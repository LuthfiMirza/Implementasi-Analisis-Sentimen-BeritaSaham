"""PRED1 T5 (P1e) — Walk-forward OOS evaluation of V6A trained ONLY on Official 10, tested on non-official stocks.

Locked rules (docs/research/PRED1_PLAN_perbaikan_prediksi.md §5 P1e & §6):
- Model: V6A settings (RandomForestClassifier n_estimators=160, max_depth=8, min_samples_leaf=20,
  class_weight="balanced_subsample", random_state=42; 15 V6A technical features; label ±1.5% over 5 bars).
- Trained ONLY on the 10 official tickers (`BBCA, BBRI, BMRI, TLKM, ASII, GOTO, INDF, ICBP, ADRO, UNVR`).
- Evaluated on non-official stocks over the exact same test windows (`build_folds`, purge=5, min_train=252,
  test=126, latest 8 folds) using the T4 frozen dataset (`quant/research_pred1/cache/`).
- Cross-section rank matches T2 P1a serving semantics: official 10 ranked among official 10; each
  non-official ticker ranked among official 10 + itself.
- Daily jumps > 35% on `adj_close` in the forward 5-bar label window are excluded from labels (not hand-repaired).
- Pass gate: mean(accuracy - majority_class_share) >= 0.03 (3 pp) AND positive in >= 6 of 8 folds.
"""
from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
from typing import Iterable, Sequence

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
QUANT_DIR = HERE.parent
LARAVEL_ROOT = QUANT_DIR.parent
if str(QUANT_DIR) not in sys.path:
    sys.path.insert(0, str(QUANT_DIR))

from rebuild_prediction_research_dataset_v2 import (
    calculate_rsi_series,
    label_direction,
)
from research_pred1.data import (
    CACHE_DIR,
    DAILY_JUMP_THRESHOLD,
    MANDATORY_LIMITATIONS,
    OFFICIAL_10_TICKERS,
    label_jump_contaminated_mask,
    load_all_tickers,
    load_ihsg,
    load_manifest,
    normalize_tickers,
    parse_env_file,
)
from train_prediction_models import (
    CLASS_ORDER,
    V2_NO_SENTIMENT_FEATURE_COLUMNS,
    build_folds,
    build_random_forest_pipeline,
    evaluate_predictions,
)

DEFAULT_OUTPUT_PATH = LARAVEL_ROOT / "output" / "research_pred1" / "p1e_non_official_v6a.json"
V6A_LABEL_THRESHOLD = 0.015
MIN_TRAIN_DAYS = 252
TEST_WINDOW_DAYS = 126
PURGE_DAYS = 5
MAX_FOLDS = 8
PASS_MEAN_DIFF_THRESHOLD = 0.03
PASS_POSITIVE_FOLDS_MIN = 6


def fetch_active_stocks_from_db(env_path: Path | None = None) -> list[str]:
    """Read-only SELECT of active stock codes from `stocks` table."""
    env = parse_env_file(env_path or (LARAVEL_ROOT / ".env"))
    host = os.environ.get("DB_HOST") or env.get("DB_HOST") or "127.0.0.1"
    port = int(os.environ.get("DB_PORT") or env.get("DB_PORT") or 3306)
    database = os.environ.get("DB_DATABASE") or env.get("DB_DATABASE") or "sentimena_dashboard"
    user = os.environ.get("DB_USERNAME") or env.get("DB_USERNAME") or "root"
    password = os.environ.get("DB_PASSWORD") if "DB_PASSWORD" in os.environ else env.get("DB_PASSWORD", "")

    sql = "SELECT UPPER(TRIM(code)) FROM stocks WHERE is_active = 1 ORDER BY code"
    try:
        import pymysql  # type: ignore

        conn = pymysql.connect(host=host, port=port, user=user, password=password, database=database, charset="utf8mb4", read_timeout=30)
        try:
            with conn.cursor() as cur:
                cur.execute(sql)
                rows = [r[0] for r in cur.fetchall()]
        finally:
            conn.close()
        return normalize_tickers(rows)
    except ImportError:
        mysql_bin = shutil.which("mysql") or "/Applications/XAMPP/xamppfiles/bin/mysql"
        cmd = [mysql_bin, f"-h{host}", f"-P{port}", f"-u{user}", "-N", "-B", database, "-e", sql]
        env_run = os.environ.copy()
        if password:
            env_run["MYSQL_PWD"] = password
        proc = subprocess.run(cmd, capture_output=True, text=True, check=True, timeout=30, env=env_run)
        return normalize_tickers(proc.stdout.splitlines())


def compute_rank_against_sorted_official(value: float, sorted_official_returns: np.ndarray) -> float:
    """Normalized average 0-based rank of `value` inserted into `sorted_official_returns` (10 official + self)."""
    k = int(len(sorted_official_returns))
    if k == 0:
        return 0.5
    eps = 1e-7
    less = int(np.searchsorted(sorted_official_returns, value - eps, side="left"))
    le = int(np.searchsorted(sorted_official_returns, value + eps, side="right"))
    avg_rank = (less + le) / 2.0
    return round(avg_rank / float(k), 6)


def compute_official_rank_map(official_rows: pd.DataFrame) -> dict[pd.Timestamp, np.ndarray]:
    """Return sorted array of official return_5d per reference_date for fast official+self ranking."""
    valid = official_rows.dropna(subset=["return_5d"])[["reference_date", "return_5d"]]
    by_date: dict[pd.Timestamp, np.ndarray] = {}
    for dt, group in valid.groupby("reference_date"):
        by_date[dt] = np.sort(group["return_5d"].to_numpy(dtype=float))
    return by_date


def adjust_ohlcv_df(raw_df: pd.DataFrame) -> pd.DataFrame:
    """In-memory equivalent of rebuild_prediction_research_dataset_v2.adjusted_stock_frame."""
    frame = raw_df.copy()
    frame["date"] = pd.to_datetime(frame["date"], errors="coerce")
    frame = frame.dropna(subset=["date"]).sort_values("date").drop_duplicates(subset=["date"], keep="last").reset_index(drop=True)
    close_raw = pd.to_numeric(frame["close"], errors="coerce")
    adj_raw = pd.to_numeric(frame["adj_close"], errors="coerce")
    factor = np.where((close_raw != 0.0) & adj_raw.notna(), adj_raw / close_raw, 1.0)
    frame["close_adj"] = adj_raw.fillna(close_raw).astype(float)
    frame["high_adj"] = pd.to_numeric(frame["high"], errors="coerce").astype(float) * factor
    frame["low_adj"] = pd.to_numeric(frame["low"], errors="coerce").astype(float) * factor
    frame["volume"] = pd.to_numeric(frame["volume"], errors="coerce").fillna(0.0).astype(float)
    return frame


def compute_ihsg_regime_df(ihsg_df: pd.DataFrame) -> pd.DataFrame:
    """In-memory equivalent of rebuild_prediction_research_dataset_v2.build_ihsg_regime."""
    frame = adjust_ohlcv_df(ihsg_df)
    close = frame["close_adj"]
    ema50 = close.ewm(span=50, adjust=False).mean()
    ema200 = close.ewm(span=200, adjust=False).mean()
    bullish = (ema50 > ema200).astype(float)
    bullish.iloc[:199] = np.nan

    durations: list[float] = []
    current_duration = 0
    previous_state: float | None = None
    for value in bullish.tolist():
        if pd.isna(value):
            current_duration = 0
            durations.append(np.nan)
            continue
        state = float(value)
        if previous_state is None or state != previous_state:
            current_duration = 1
        else:
            current_duration += 1
        durations.append(float(current_duration))
        previous_state = state

    return pd.DataFrame(
        {
            "reference_date": frame["date"],
            "market_regime_bullish": bullish.astype(float),
            "regime_duration": durations,
        }
    )


def build_ticker_v6a_frame(
    ticker: str,
    raw_df: pd.DataFrame,
    ihsg_regime: pd.DataFrame,
    *,
    jump_threshold: float = DAILY_JUMP_THRESHOLD,
) -> tuple[pd.DataFrame, int]:
    """Build V6A feature + label frame for a single ticker (excluding >35% jump-contaminated labels)."""
    if raw_df.empty or len(raw_df) < 60:
        return pd.DataFrame(), 0

    frame = adjust_ohlcv_df(raw_df)
    if len(frame) < 60:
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
    frame["ticker"] = ticker

    # Future 5-bar return on adj_close (same basis as V6A label_v2)
    future_ret_5d = (close.shift(-5) / close) - 1.0
    frame["future_return_5d"] = future_ret_5d
    frame["label_v2"] = pd.Series(label_direction(future_ret_5d, V6A_LABEL_THRESHOLD), index=frame.index, dtype="object")
    frame.loc[~np.isfinite(future_ret_5d), "label_v2"] = pd.NA

    # Exclude labels whose forward 5-bar window (t, t+5] contains a daily jump > 35%
    jump_mask = label_jump_contaminated_mask(frame, horizon=5, threshold=jump_threshold, price_col="close_adj")
    has_label = frame["label_v2"].notna()
    jump_excluded = int((jump_mask & has_label).sum())
    frame.loc[jump_mask, "label_v2"] = pd.NA

    # Replace ±inf (e.g., volume_ma20 == 0 on illiquid stocks) with NaN
    numeric_cols = [c for c in V2_NO_SENTIMENT_FEATURE_COLUMNS if c in frame.columns]
    for col in numeric_cols:
        frame[col] = pd.to_numeric(frame[col], errors="coerce").replace([np.inf, -np.inf], np.nan)

    frame = frame.rename(columns={"date": "reference_date"})
    merged = frame.merge(ihsg_regime, on="reference_date", how="left")
    keep_cols = ["ticker", "reference_date", "label_v2", "future_return_5d"] + [
        c for c in V2_NO_SENTIMENT_FEATURE_COLUMNS if c != "return_5d_cross_section_rank"
    ]
    return merged[keep_cols], jump_excluded


def apply_p1a_cross_section_ranks(
    official_df: pd.DataFrame,
    other_df: pd.DataFrame,
) -> tuple[pd.DataFrame, pd.DataFrame]:
    """Apply T2 P1a cross-section rank: official 10 among official 10; non-official among official 10 + self."""
    off = official_df.copy()
    oth = other_df.copy()

    # Official 10 ranked strictly among official 10 per date (exact tie-averaging)
    off["return_5d_cross_section_rank"] = np.nan
    valid_mask = off["return_5d"].notna()
    if valid_mask.any():
        grouped = off.loc[valid_mask].groupby("reference_date")["return_5d"]
        ranks = grouped.rank(method="average", ascending=True)
        sizes = grouped.transform("count")
        off.loc[valid_mask, "return_5d_cross_section_rank"] = np.where(
            sizes > 1,
            ((ranks - 1.0) / (sizes - 1.0)).round(6),
            0.5,
        )

    sorted_official_by_date = compute_official_rank_map(off)

    if not oth.empty:
        dates = oth["reference_date"].tolist()
        rets = oth["return_5d"].to_numpy(dtype=float)
        out_ranks = np.full(len(oth), np.nan, dtype=float)
        for i, (dt, val) in enumerate(zip(dates, rets)):
            if np.isnan(val):
                continue
            arr = sorted_official_by_date.get(dt)
            if arr is None or len(arr) == 0:
                out_ranks[i] = 0.5
            else:
                out_ranks[i] = compute_rank_against_sorted_official(float(val), arr)
        oth["return_5d_cross_section_rank"] = out_ranks
    else:
        oth["return_5d_cross_section_rank"] = pd.Series(dtype=float)

    return off, oth


def evaluate_p1e_gate(fold_rows: list[dict[str, object]]) -> dict[str, object]:
    """Apply locked §5 P1e pass/fail gate on per-fold accuracy - majority_class_share."""
    if not fold_rows:
        return {
            "passed": False,
            "fold_count": 0,
            "mean_accuracy": None,
            "mean_majority_share": None,
            "mean_diff": None,
            "mean_diff_pp": None,
            "positive_folds": 0,
            "required_mean_diff_pp": round(PASS_MEAN_DIFF_THRESHOLD * 100.0, 2),
            "required_positive_folds": PASS_POSITIVE_FOLDS_MIN,
        }

    accs = [float(r["accuracy"]) for r in fold_rows]
    majs = [float(r["majority_share"]) for r in fold_rows]
    diffs = [float(r["diff"]) for r in fold_rows]
    train_maj_diffs = [float(r["diff_vs_train_majority"]) for r in fold_rows]
    f1s = [float(r["f1_macro"]) for r in fold_rows]

    mean_diff = float(np.mean(diffs))
    positive_folds = sum(1 for d in diffs if d > 0.0)
    passed = (len(fold_rows) >= MAX_FOLDS) and (mean_diff >= PASS_MEAN_DIFF_THRESHOLD) and (positive_folds >= PASS_POSITIVE_FOLDS_MIN)

    return {
        "passed": bool(passed),
        "fold_count": len(fold_rows),
        "total_eval_rows": int(sum(int(r["n_rows"]) for r in fold_rows)),
        "mean_accuracy": round(float(np.mean(accs)), 6),
        "mean_majority_share": round(float(np.mean(majs)), 6),
        "mean_diff": round(mean_diff, 6),
        "mean_diff_pp": round(mean_diff * 100.0, 2),
        "mean_diff_vs_train_majority_pp": round(float(np.mean(train_maj_diffs)) * 100.0, 2),
        "mean_f1_macro": round(float(np.mean(f1s)), 6),
        "positive_folds": int(positive_folds),
        "required_mean_diff_pp": round(PASS_MEAN_DIFF_THRESHOLD * 100.0, 2),
        "required_positive_folds": PASS_POSITIVE_FOLDS_MIN,
    }


def run_p1e_evaluation(
    ihsg_df: pd.DataFrame,
    ticker_frames: dict[str, pd.DataFrame],
    *,
    official_tickers: Sequence[str] = OFFICIAL_10_TICKERS,
    active_non_official_tickers: Iterable[str] | None = None,
    min_train_days: int = MIN_TRAIN_DAYS,
    test_window_days: int = TEST_WINDOW_DAYS,
    purge_days: int = PURGE_DAYS,
    max_folds: int = MAX_FOLDS,
) -> dict[str, object]:
    """Run P1e walk-forward evaluation: train V6A strictly on official_tickers, evaluate on non-official stocks."""
    official_set = {t.strip().upper() for t in official_tickers}
    active_non_official_set = (
        {t.strip().upper() for t in active_non_official_tickers if t.strip().upper() not in official_set}
        if active_non_official_tickers is not None
        else None
    )

    ihsg_regime = compute_ihsg_regime_df(ihsg_df)

    official_parts: list[pd.DataFrame] = []
    other_parts: list[pd.DataFrame] = []
    jump_excluded_official = 0
    jump_excluded_other = 0

    for code, df in sorted(ticker_frames.items()):
        upper = code.strip().upper()
        part, j_excl = build_ticker_v6a_frame(upper, df, ihsg_regime)
        if part.empty:
            continue
        if upper in official_set:
            official_parts.append(part)
            jump_excluded_official += j_excl
        else:
            other_parts.append(part)
            jump_excluded_other += j_excl

    if not official_parts:
        raise RuntimeError("No official ticker feature frames could be built.")

    official_df = pd.concat(official_parts, ignore_index=True)
    other_df = pd.concat(other_parts, ignore_index=True) if other_parts else pd.DataFrame()

    official_df, other_df = apply_p1a_cross_section_ranks(official_df, other_df)

    # Drop incomplete feature rows or missing labels (matching serving isIncomplete + export)
    required_cols = [*V2_NO_SENTIMENT_FEATURE_COLUMNS, "label_v2"]
    official_df = official_df.dropna(subset=required_cols).sort_values(["reference_date", "ticker"]).reset_index(drop=True)
    if not other_df.empty:
        other_df = other_df.dropna(subset=required_cols).sort_values(["reference_date", "ticker"]).reset_index(drop=True)

    unique_dates = list(pd.Series(official_df["reference_date"].unique()).sort_values())
    all_folds = build_folds(unique_dates, min_train_days=min_train_days, test_window_days=test_window_days, purge_days=purge_days)
    folds = all_folds[-max_folds:]
    if not folds:
        raise RuntimeError("Not enough dates to construct walk-forward folds.")

    # Subsets to evaluate on the exact same 8 test windows:
    # 1) active_non_official (app's ~120 active stocks outside official 10 — primary)
    # 2) active_non_official_ex_bumi_dewa (same excluding BUMI & DEWA)
    # 3) all_t4_non_official (all ~908 non-official tickers in T4 frozen cache)
    # 4) official_10_oos (reference benchmark on official 10 test rows)
    buckets: dict[str, list[dict[str, object]]] = {
        "all_t4_non_official": [],
        "official_10_oos": [],
    }
    if active_non_official_set is not None:
        buckets["active_non_official"] = []
        buckets["active_non_official_ex_bumi_dewa"] = []

    date_index_map = {dt: idx for idx, dt in enumerate(unique_dates)}

    for fold_id, fold in enumerate(folds, start=1):
        # Strict purge verification
        train_end_pos = date_index_map[fold.train_end]
        test_start_pos = date_index_map[fold.test_start]
        actual_purge_gap = test_start_pos - train_end_pos - 1
        if actual_purge_gap < purge_days:
            raise RuntimeError(f"Purge gap violation: {actual_purge_gap} < {purge_days}")

        train_df = official_df[official_df["reference_date"] <= fold.train_end]
        if not set(train_df["ticker"].unique()).issubset(official_set):
            raise RuntimeError("Non-official ticker leaked into training set!")

        model = build_random_forest_pipeline(V2_NO_SENTIMENT_FEATURE_COLUMNS, class_weight="balanced_subsample")
        model.fit(train_df[V2_NO_SENTIMENT_FEATURE_COLUMNS], train_df["label_v2"])
        train_majority_class = str(train_df["label_v2"].mode().iloc[0])

        def _eval_subset(sub: pd.DataFrame) -> dict[str, object] | None:
            if sub.empty:
                return None
            y_true = sub["label_v2"]
            y_pred = pd.Series(model.predict(sub[V2_NO_SENTIMENT_FEATURE_COLUMNS]), index=sub.index)
            metrics = evaluate_predictions(y_true, y_pred, CLASS_ORDER)
            accuracy = float(metrics["directional_accuracy"])
            majority_share = float(y_true.value_counts(normalize=True).max())
            train_maj_acc = float((y_true == train_majority_class).mean())
            return {
                "fold_id": fold_id,
                "train_start": str(pd.Timestamp(train_df["reference_date"].min()).date()),
                "train_end": str(pd.Timestamp(fold.train_end).date()),
                "test_start": str(pd.Timestamp(fold.test_start).date()),
                "test_end": str(pd.Timestamp(fold.test_end).date()),
                "purge_gap_trading_days": int(actual_purge_gap),
                "train_rows": int(len(train_df)),
                "n_rows": int(len(sub)),
                "n_tickers": int(sub["ticker"].nunique()),
                "accuracy": round(accuracy, 6),
                "majority_share": round(majority_share, 6),
                "diff": round(accuracy - majority_share, 6),
                "train_majority_class": train_majority_class,
                "train_majority_accuracy": round(train_maj_acc, 6),
                "diff_vs_train_majority": round(accuracy - train_maj_acc, 6),
                "f1_macro": round(float(metrics["f1_macro"]), 6),
            }

        off_test = official_df[(official_df["reference_date"] >= fold.test_start) & (official_df["reference_date"] <= fold.test_end)]
        rec_off = _eval_subset(off_test)
        if rec_off is not None:
            buckets["official_10_oos"].append(rec_off)

        if not other_df.empty:
            oth_test = other_df[(other_df["reference_date"] >= fold.test_start) & (other_df["reference_date"] <= fold.test_end)]
            rec_all = _eval_subset(oth_test)
            if rec_all is not None:
                buckets["all_t4_non_official"].append(rec_all)

            if active_non_official_set is not None:
                act_test = oth_test[oth_test["ticker"].isin(active_non_official_set)]
                rec_act = _eval_subset(act_test)
                if rec_act is not None:
                    buckets["active_non_official"].append(rec_act)

                act_ex = act_test[~act_test["ticker"].isin({"BUMI", "DEWA"})]
                rec_act_ex = _eval_subset(act_ex)
                if rec_act_ex is not None:
                    buckets["active_non_official_ex_bumi_dewa"].append(rec_act_ex)

    summaries = {name: evaluate_p1e_gate(rows) for name, rows in buckets.items()}
    return {
        "config": {
            "model": "v6a_random_forest",
            "feature_columns": list(V2_NO_SENTIMENT_FEATURE_COLUMNS),
            "label_threshold": V6A_LABEL_THRESHOLD,
            "official_tickers": list(official_tickers),
            "min_train_days": min_train_days,
            "test_window_days": test_window_days,
            "purge_days": purge_days,
            "max_folds": max_folds,
            "pass_mean_diff_pp": round(PASS_MEAN_DIFF_THRESHOLD * 100.0, 2),
            "pass_positive_folds_min": PASS_POSITIVE_FOLDS_MIN,
        },
        "data_counts": {
            "official_10_clean_rows": int(len(official_df)),
            "other_t4_clean_rows": int(len(other_df)),
            "other_t4_tickers_with_clean_rows": int(other_df["ticker"].nunique()) if not other_df.empty else 0,
            "active_non_official_requested": len(active_non_official_set) if active_non_official_set is not None else None,
            "jump_excluded_rows_official10": jump_excluded_official,
            "jump_excluded_rows_other": jump_excluded_other,
        },
        "summaries": summaries,
        "folds": buckets,
        "limitations": list(MANDATORY_LIMITATIONS),
    }


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Run PRED1 T5 (P1e) non-official V6A walk-forward study.")
    parser.add_argument("--cache-dir", default=str(CACHE_DIR))
    parser.add_argument("--output", default=str(DEFAULT_OUTPUT_PATH))
    args = parser.parse_args(argv)

    cache_dir = Path(args.cache_dir)
    manifest = load_manifest(cache_dir)
    ihsg = load_ihsg(cache_dir)
    all_tickers = load_all_tickers(cache_dir)
    active_stocks = fetch_active_stocks_from_db()

    result = run_p1e_evaluation(
        ihsg,
        all_tickers,
        official_tickers=OFFICIAL_10_TICKERS,
        active_non_official_tickers=active_stocks,
    )
    result["dataset_freeze_date"] = manifest.get("freeze_date_inclusive")
    result["dataset_sha256"] = manifest.get("dataset_sha256")

    out_path = Path(args.output)
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")

    print(json.dumps({"output": str(out_path), "data_counts": result["data_counts"], "summaries": result["summaries"]}, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
