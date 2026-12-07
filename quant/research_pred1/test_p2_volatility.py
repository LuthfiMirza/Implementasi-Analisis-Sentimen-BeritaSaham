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

from research_pred1 import p2_volatility as p2


def _make_stock(dates: pd.DatetimeIndex, seed: int, daily_vol: float, close_start: float = 1000.0, volume: int = 20_000_000) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    rets = rng.normal(0.0, daily_vol, size=len(dates))
    prices = [close_start]
    for r in rets[1:]:
        prices.append(max(close_start * 0.4, prices[-1] * (1.0 + float(r))))
    arr = np.array(prices, dtype=float)
    return pd.DataFrame(
        {
            "date": dates,
            "open": arr,
            "high": arr * (1.0 + daily_vol),
            "low": arr * max(0.5, 1.0 - daily_vol),
            "close": arr,
            "adj_close": arr,
            "volume": np.full(len(dates), volume, dtype=float),
            "dividends": 0.0,
            "splits": 0.0,
            "source": "synthetic",
        }
    )


class P2VolatilityStudyTest(unittest.TestCase):
    def test_assign_tiers_exact_20_40_40_split(self) -> None:
        scores = pd.Series([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], index=[f"T{i}" for i in range(1, 11)])
        tiers = p2.assign_tiers_from_scores(scores)
        self.assertEqual(["rendah"] * 4 + ["sedang"] * 4 + ["tinggi"] * 2, tiers.tolist())

    def test_point_in_time_invariance_and_universe_filters(self) -> None:
        dates = pd.bdate_range("2021-01-04", periods=320)
        ihsg = _make_stock(dates, seed=1, daily_vol=0.008, close_start=7000.0, volume=100_000_000)

        s_liquid1 = _make_stock(dates, seed=10, daily_vol=0.005, close_start=1000.0, volume=30_000_000)  # turnover ~30B >= 10B
        s_liquid2 = _make_stock(dates, seed=13, daily_vol=0.012, close_start=1200.0, volume=25_000_000)  # higher vol
        s_liquid3 = _make_stock(dates, seed=14, daily_vol=0.002, close_start=1500.0, volume=20_000_000)  # lower vol
        s_illiquid = _make_stock(dates, seed=11, daily_vol=0.005, close_start=1000.0, volume=1_000_000)  # turnover ~1B < 10B
        s_penny = _make_stock(dates, seed=12, daily_vol=0.005, close_start=60.0, volume=300_000_000)  # close < 100

        panel1, _ = p2.compute_panel(
            ihsg,
            {"LIQ1": s_liquid1, "LIQ2": s_liquid2, "LIQ3": s_liquid3, "ILLIQ": s_illiquid, "PENNY": s_penny},
            min_year=2021,
        )
        # Only LIQ1/LIQ2/LIQ3 pass universe filter (from bar 252 onward)
        self.assertEqual({"LIQ1", "LIQ2", "LIQ3"}, set(panel1["ticker"].unique()))
        self.assertEqual(3 * (320 - 251), len(panel1))

        # Mutate prices strictly after date t -> features, universe, cross-section rank, and tier_a at t MUST be identical for ALL tickers
        cutoff_idx = 280
        cutoff_date = dates[cutoff_idx]
        s_mutated = s_liquid1.copy()
        s_mutated.loc[cutoff_idx + 1 :, ["open", "high", "low", "close", "adj_close"]] *= 3.0
        panel2, stats2 = p2.compute_panel(
            ihsg,
            {"LIQ1": s_mutated, "LIQ2": s_liquid2, "LIQ3": s_liquid3, "ILLIQ": s_illiquid, "PENNY": s_penny},
            min_year=2021,
        )
        r1 = panel1[panel1["reference_date"] == cutoff_date].sort_values("ticker").reset_index(drop=True)
        r2 = panel2[panel2["reference_date"] == cutoff_date].sort_values("ticker").reset_index(drop=True)
        self.assertEqual(r1["ticker"].tolist(), r2["ticker"].tolist())
        self.assertEqual(r1["tier_a"].tolist(), r2["tier_a"].tolist())
        np.testing.assert_allclose(r1["atr14_pct"].to_numpy(), r2["atr14_pct"].to_numpy(), rtol=0, atol=0)
        np.testing.assert_allclose(r1["return_5d_cross_section_rank"].to_numpy(), r2["return_5d_cross_section_rank"].to_numpy(), rtol=0, atol=0)
        # Because s_mutated jumps +200% (>35%) at cutoff_idx+1, label at cutoff_date on LIQ1 is excluded (NaN) while LIQ2/LIQ3 remain intact
        self.assertTrue(pd.isna(r2.loc[r2["ticker"] == "LIQ1", "big_move_5d"].iloc[0]))
        self.assertFalse(pd.isna(r2.loc[r2["ticker"] == "LIQ2", "big_move_5d"].iloc[0]))
        self.assertGreaterEqual(stats2["jump_excluded_rows"], 5)

    def test_selection_pass_gate_and_5pp_display_gate(self) -> None:
        def _yr(f_all, f_high, f_low):
            return {
                "freq_all": f_all,
                "tinggi": {"freq": f_high, "n": 100},
                "sedang": {"freq": f_all, "n": 200},
                "rendah": {"freq": f_low, "n": 200},
            }

        # Case 1: A passes all 4 years (high >= 1.5x, low <= 0.75x) and within ±5pp of 0.50 baseline; B only beats A by >=3pp in 2/4 years -> select A, show freq
        ya = {2023: _yr(0.30, 0.48, 0.18), 2024: _yr(0.30, 0.52, 0.20), 2025: _yr(0.30, 0.49, 0.21), 2026: _yr(0.30, 0.51, 0.19)}
        yb = {2023: _yr(0.30, 0.52, 0.18), 2024: _yr(0.30, 0.56, 0.20), 2025: _yr(0.30, 0.50, 0.21), 2026: _yr(0.30, 0.52, 0.19)}
        base = _yr(0.30, 0.50, 0.20)
        dec = p2.evaluate_p2_rules(ya, yb, base, base)
        self.assertEqual("A", dec["selected_candidate"])
        self.assertTrue(dec["passed"])
        self.assertTrue(dec["show_frequency_numbers"])

        # Case 2: B beats A by >=3pp in 3/4 years -> select B; if 2026 drifts by +7pp from baseline -> passed=True, show_frequency_numbers=False
        yb2 = {2023: _yr(0.30, 0.52, 0.18), 2024: _yr(0.30, 0.56, 0.20), 2025: _yr(0.30, 0.53, 0.21), 2026: _yr(0.30, 0.57, 0.19)}
        dec2 = p2.evaluate_p2_rules(ya, yb2, base, base)
        self.assertEqual("B", dec2["selected_candidate"])
        self.assertTrue(dec2["passed"])
        self.assertFalse(dec2["show_frequency_numbers"])

        # Case 3: One year fails low <= 0.75 * all -> passed=False
        ya_fail = dict(ya)
        ya_fail[2025] = _yr(0.30, 0.50, 0.24)  # 0.24 > 0.225
        dec3 = p2.evaluate_p2_rules(ya_fail, ya_fail, base, base)
        self.assertFalse(dec3["passed"])
        self.assertFalse(dec3["show_frequency_numbers"])

    def test_purged_train_end_has_exact_5_trading_day_gap(self) -> None:
        dates = pd.bdate_range("2022-01-03", periods=400)
        arr = dates.to_numpy()
        test_start = pd.Timestamp(dates[260])
        train_end = p2.compute_purged_train_end(arr, test_start, purge_days=5)
        self.assertEqual(pd.Timestamp(dates[254]), train_end)


if __name__ == "__main__":
    unittest.main()
