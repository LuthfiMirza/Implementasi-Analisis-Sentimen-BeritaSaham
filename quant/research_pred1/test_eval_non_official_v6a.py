from __future__ import annotations

from pathlib import Path
import sys
import unittest

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
QUANT_DIR = HERE.parent
if str(QUANT_DIR) not in sys.path:
    sys.path.insert(0, str(QUANT_DIR))

from research_pred1.eval_non_official_v6a import (
    apply_p1a_cross_section_ranks,
    compute_rank_against_sorted_official,
    evaluate_p1e_gate,
    run_p1e_evaluation,
)


def _synthetic_ohlcv(dates: pd.DatetimeIndex, seed: int, drift: float = 0.0005, jump_idx: int | None = None) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    rets = rng.normal(drift, 0.015, size=len(dates))
    prices = [1000.0]
    for r in rets[1:]:
        prices.append(max(50.0, prices[-1] * (1.0 + float(r))))
    if jump_idx is not None and 0 < jump_idx < len(prices):
        # Inject >35% daily jump (+60%)
        factor = 1.60
        for j in range(jump_idx, len(prices)):
            prices[j] *= factor
    arr = np.array(prices, dtype=float)
    vols = rng.integers(500_000, 3_000_000, size=len(dates))
    return pd.DataFrame(
        {
            "date": dates,
            "open": arr * 0.998,
            "high": arr * 1.015,
            "low": arr * 0.985,
            "close": arr,
            "adj_close": arr,
            "volume": vols,
            "dividends": 0.0,
            "splits": 0.0,
            "source": "synthetic",
        }
    )


class EvalNonOfficialV6aTest(unittest.TestCase):
    def test_cross_section_rank_official_and_official_plus_self_matches_naive_formula(self) -> None:
        dt = pd.Timestamp("2025-06-02")
        official_vals = [-0.05, -0.03, -0.01, 0.0, 0.01, 0.02, 0.02, 0.04, 0.06, 0.08]
        official_codes = ["BBCA", "BBRI", "BMRI", "TLKM", "ASII", "GOTO", "INDF", "ICBP", "ADRO", "UNVR"]

        off_df = pd.DataFrame({"ticker": official_codes, "reference_date": [dt] * 10, "return_5d": official_vals})
        oth_df = pd.DataFrame(
            {
                "ticker": ["BRPT", "BUMI", "ANTM", "TIE2"],
                "reference_date": [dt] * 4,
                "return_5d": [0.25, -0.25, 0.03, 0.02],
            }
        )
        ranked_off, ranked_oth = apply_p1a_cross_section_ranks(off_df, oth_df)

        # Official tie GOTO & INDF at index 5,6 -> avg 5.5 / 9 = 0.611111
        self.assertAlmostEqual(5.5 / 9.0, float(ranked_off.loc[ranked_off["ticker"] == "GOTO", "return_5d_cross_section_rank"].iloc[0]), places=6)
        self.assertAlmostEqual(0.0, float(ranked_off.loc[ranked_off["ticker"] == "BBCA", "return_5d_cross_section_rank"].iloc[0]), places=6)
        self.assertAlmostEqual(1.0, float(ranked_off.loc[ranked_off["ticker"] == "UNVR", "return_5d_cross_section_rank"].iloc[0]), places=6)

        # Non-official ranked strictly among 10 official + self (ignoring other non-officials)
        oth_map = dict(zip(ranked_oth["ticker"], ranked_oth["return_5d_cross_section_rank"]))
        self.assertAlmostEqual(1.0, float(oth_map["BRPT"]), places=6)
        self.assertAlmostEqual(0.0, float(oth_map["BUMI"]), places=6)
        self.assertAlmostEqual(0.7, float(oth_map["ANTM"]), places=6)
        # TIE2 = 0.02 ties with GOTO and INDF -> positions 5, 6, 7 in 11-item list -> avg 6.0 / 10 = 0.6
        self.assertAlmostEqual(0.6, float(oth_map["TIE2"]), places=6)
        self.assertAlmostEqual(0.6, compute_rank_against_sorted_official(0.02, np.sort(official_vals)), places=6)

    def test_gate_logic_exact_thresholds(self) -> None:
        # Exact boundary: 6 positive folds (+0.05) and 2 negative folds (-0.03) => mean diff = +0.03 -> PASS
        passing = [{"accuracy": 0.45, "majority_share": 0.40, "diff": 0.05, "diff_vs_train_majority": 0.05, "f1_macro": 0.40, "n_rows": 100} for _ in range(6)] + [
            {"accuracy": 0.37, "majority_share": 0.40, "diff": -0.03, "diff_vs_train_majority": -0.03, "f1_macro": 0.35, "n_rows": 100},
            {"accuracy": 0.37, "majority_share": 0.40, "diff": -0.03, "diff_vs_train_majority": -0.03, "f1_macro": 0.35, "n_rows": 100},
        ]
        self.assertTrue(evaluate_p1e_gate(passing)["passed"])

        # Mean diff >= 0.03 but only 5 positive folds -> FAIL
        only_5_pos = [{"accuracy": 0.48, "majority_share": 0.40, "diff": 0.08, "diff_vs_train_majority": 0.08, "f1_macro": 0.40, "n_rows": 100} for _ in range(5)] + [
            {"accuracy": 0.39, "majority_share": 0.40, "diff": -0.01, "diff_vs_train_majority": -0.01, "f1_macro": 0.35, "n_rows": 100} for _ in range(3)
        ]
        self.assertFalse(evaluate_p1e_gate(only_5_pos)["passed"])

        # 8 positive folds but mean diff = +0.025 < 0.03 -> FAIL
        too_small = [{"accuracy": 0.425, "majority_share": 0.40, "diff": 0.025, "diff_vs_train_majority": 0.025, "f1_macro": 0.40, "n_rows": 100} for _ in range(8)]
        self.assertFalse(evaluate_p1e_gate(too_small)["passed"])

    def test_end_to_end_walk_forward_enforces_official_only_train_purge_and_jump_exclusion(self) -> None:
        dates = pd.bdate_range("2020-01-02", periods=620)
        ihsg = _synthetic_ohlcv(dates, seed=1, drift=0.0004)
        frames = {
            "BBCA": _synthetic_ohlcv(dates, seed=10),
            "BBRI": _synthetic_ohlcv(dates, seed=11),
            "BRPT": _synthetic_ohlcv(dates, seed=20, jump_idx=400),
            "ANTM": _synthetic_ohlcv(dates, seed=21),
        }
        result = run_p1e_evaluation(
            ihsg,
            frames,
            official_tickers=("BBCA", "BBRI"),
            active_non_official_tickers=("BRPT", "ANTM"),
            min_train_days=100,
            test_window_days=40,
            purge_days=5,
            max_folds=4,
        )
        self.assertGreaterEqual(result["data_counts"]["jump_excluded_rows_other"], 5)
        self.assertEqual(4, len(result["folds"]["active_non_official"]))
        for fold in result["folds"]["active_non_official"]:
            self.assertGreaterEqual(fold["purge_gap_trading_days"], 5)
            self.assertLess(fold["train_end"], fold["test_start"])


if __name__ == "__main__":
    unittest.main()
