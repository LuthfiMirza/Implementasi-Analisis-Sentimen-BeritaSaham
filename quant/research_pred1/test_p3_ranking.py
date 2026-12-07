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

from research_pred1 import p3_ranking as p3


def _make_ohlcv(
    dates: pd.DatetimeIndex,
    seed: int,
    *,
    close_start: float = 1000.0,
    volume: float = 20_000_000.0,
    drift: float = 0.0004,
    vol: float = 0.015,
) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    rets = rng.normal(drift, vol, size=len(dates))
    prices = [close_start]
    for r in rets[1:]:
        prices.append(max(close_start * 0.2, prices[-1] * (1.0 + float(r))))
    arr = np.array(prices, dtype=float)
    return pd.DataFrame(
        {
            "date": dates,
            "open": arr * 0.999,
            "high": arr * 1.015,
            "low": arr * 0.985,
            "close": arr,
            "adj_close": arr,
            "volume": np.full(len(dates), volume, dtype=float),
            "dividends": 0.0,
            "splits": 0.0,
            "source": "synthetic",
        }
    )


class P3RankingEngineTest(unittest.TestCase):
    def test_feature_list_and_model_params_match_locked_spec(self) -> None:
        self.assertEqual(19, len(p3.P3_FEATURE_COLUMNS))
        self.assertNotIn("market_regime_bullish", p3.P3_FEATURE_COLUMNS)
        self.assertNotIn("regime_duration", p3.P3_FEATURE_COLUMNS)
        for extra in ("return_60d", "return_120d", "return_250d", "dist_from_high_252d", "volatility_20d", "log_median_turnover_60d"):
            self.assertIn(extra, p3.P3_FEATURE_COLUMNS)

        model = p3.build_p3_model()
        self.assertEqual(0.05, model.learning_rate)
        self.assertEqual(3, model.max_depth)
        self.assertEqual(300, model.max_iter)
        self.assertEqual(200, model.min_samples_leaf)
        self.assertEqual(42, model.random_state)

    def test_universe_filter_point_in_time(self) -> None:
        dates = pd.bdate_range("2020-01-02", periods=310)
        ihsg = _make_ohlcv(dates, seed=1, close_start=6000.0, volume=100_000_000.0, vol=0.005)
        s_ok = _make_ohlcv(dates, seed=10, close_start=1000.0, volume=20_000_000.0, vol=0.004)  # 20B >= 5B
        s_illiq = _make_ohlcv(dates, seed=11, close_start=1000.0, volume=1_000_000.0, vol=0.004)  # 1B < 5B
        s_penny = _make_ohlcv(dates, seed=12, close_start=60.0, volume=500_000_000.0, vol=0.004)  # < 100
        s_short = _make_ohlcv(dates[:200], seed=13, close_start=1000.0, volume=20_000_000.0, vol=0.004)  # < 252 bars

        panel, _, _, _ = p3.build_p3_panel(ihsg, {"OK": s_ok, "ILLIQ": s_illiq, "PENNY": s_penny, "SHORT": s_short})
        self.assertEqual({"OK"}, set(panel["ticker"].unique()))
        self.assertEqual(310 - 251, len(panel))

    def test_leakage_1_future_mutation_invariance(self) -> None:
        dates = pd.bdate_range("2020-01-02", periods=340)
        ihsg = _make_ohlcv(dates, seed=2, close_start=6000.0, volume=100_000_000.0, vol=0.005)
        frames = {
            "AAA": _make_ohlcv(dates, seed=20, close_start=1000.0, volume=20_000_000.0, vol=0.005),
            "BBB": _make_ohlcv(dates, seed=21, close_start=1200.0, volume=20_000_000.0, vol=0.005),
            "CCC": _make_ohlcv(dates, seed=22, close_start=1000.0, volume=1_000_000.0, vol=0.005),  # illiquid before t
        }
        panel1, _, _, _ = p3.build_p3_panel(ihsg, frames)

        cutoff_idx = 280
        cutoff_date = dates[cutoff_idx]
        mutated = {}
        for k, df in frames.items():
            m = df.copy()
            # Mutate strictly AFTER cutoff_date: inject +200% jump on AAA and make CCC huge volume
            if k == "AAA":
                m.loc[cutoff_idx + 2 :, ["open", "high", "low", "close", "adj_close"]] *= 3.0
            if k == "CCC":
                m.loc[cutoff_idx + 1 :, "volume"] = 500_000_000.0
            mutated[k] = m
        panel2, _, _, _ = p3.build_p3_panel(ihsg, mutated)

        r1 = panel1[panel1["reference_date"] == cutoff_date].sort_values("ticker").reset_index(drop=True)
        r2 = panel2[panel2["reference_date"] == cutoff_date].sort_values("ticker").reset_index(drop=True)
        self.assertEqual(["AAA", "BBB"], r1["ticker"].tolist())
        self.assertEqual(r1["ticker"].tolist(), r2["ticker"].tolist())
        for col in p3.P3_FEATURE_COLUMNS:
            np.testing.assert_allclose(r1[col].to_numpy(dtype=float), r2[col].to_numpy(dtype=float), rtol=0, atol=0, equal_nan=True)
        # AAA label at cutoff_date becomes NaN because of >35% jump at cutoff_idx+2 inside (t, t+20]
        self.assertTrue(pd.isna(r2.loc[r2["ticker"] == "AAA", "target_rank_20d"].iloc[0]))

    def test_leakage_3_purge_20_trading_days_and_dev_hard_truncation(self) -> None:
        dates = pd.bdate_range("2018-01-02", periods=1600)  # spans 2018..2024
        ihsg = _make_ohlcv(dates, seed=3, close_start=6000.0, volume=100_000_000.0, vol=0.006)
        frames = {f"S{i:02d}": _make_ohlcv(dates, seed=100 + i, close_start=1000.0, volume=20_000_000.0, vol=0.012) for i in range(15)}

        res = p3.run_p3_study(ihsg, frames, mode="dev", eval_years=(2020, 2021, 2022), n_random=20)
        self.assertEqual("2022-12-31", res["hard_max_date"])
        self.assertLessEqual(res["panel_stats"]["max_panel_date"], "2022-12-31")
        self.assertLessEqual(res["panel_stats"]["max_ihsg_date"], "2022-12-31")
        for period in res["model"]["periods"]:
            self.assertLessEqual(period["exit_date"], "2022-12-31")
        for fold in res["walk_forward_folds"]:
            self.assertGreaterEqual(fold["purge_gap_trading_days"], 20)
            self.assertLess(fold["max_train_date_used"], fold["test_start"])

        # CLI MUST refuse --mode final without --run-final-test
        with self.assertRaises(SystemExit):
            p3.main(["--mode", "final"])

    def test_ara_skip_on_raw_prices_and_turnover_only_fee(self) -> None:
        dates = pd.bdate_range("2022-01-03", periods=60)
        # Construct 3 tickers: A (ARA locked on entry 1), B (ex-dividend flat NOT ARA), C (normal)
        def _flat_tbl(closes, opens=None, highs=None, lows=None, adj_factor=None):
            c = np.array(closes, dtype=float)
            o = np.array(opens if opens is not None else closes, dtype=float)
            h = np.array(highs if highs is not None else closes, dtype=float)
            l = np.array(lows if lows is not None else closes, dtype=float)
            f = np.array(adj_factor if adj_factor is not None else np.ones(len(c)), dtype=float)
            return pd.DataFrame(
                {
                    "open_raw": o,
                    "high_raw": h,
                    "low_raw": l,
                    "close_raw": c,
                    "open_adj": o * f,
                    "close_adj": c * f,
                    "jump_gt_35": np.zeros(len(c), dtype=bool),
                },
                index=dates,
            )

        # Period 1: signal idx 0, entry idx 1, exit idx 21
        # Period 2: signal idx 20, entry idx 21, exit idx 41
        # Ticker A: ARA locked on idx 1 (open=high=low=125 > prev_close=100)
        a_open = np.full(60, 100.0)
        a_high = np.full(60, 100.0)
        a_low = np.full(60, 100.0)
        a_open[1] = a_high[1] = a_low[1] = 125.0
        tbl_a = _flat_tbl(np.full(60, 100.0), opens=a_open, highs=a_high, lows=a_low)

        # Ticker B: ex-dividend on idx 1 (open_raw=high_raw=low_raw=100 == prev_close_raw=100, adj_factor jumps 0.9 -> 1.0) -> NOT ARA!
        b_factor = np.ones(60)
        b_factor[:1] = 0.9
        tbl_b = _flat_tbl(np.full(60, 100.0), adj_factor=b_factor)

        # Ticker C: constant 100.0 (gross return 0%)
        tbl_c = _flat_tbl(np.full(60, 100.0))

        price_lookup = {"A": tbl_a, "B": tbl_b, "C": tbl_c}
        panel = pd.DataFrame(
            [
                # Period 1 signal (idx 0): A scored highest (skipped ARA!), B and C selected (top_n=2)
                {"ticker": "A", "reference_date": dates[0], "score": 3.0},
                {"ticker": "B", "reference_date": dates[0], "score": 2.0},
                {"ticker": "C", "reference_date": dates[0], "score": 1.0},
                # Period 2 signal (idx 20): B and C held again -> ZERO turnover in rebalance!
                {"ticker": "B", "reference_date": dates[20], "score": 3.0},
                {"ticker": "C", "reference_date": dates[20], "score": 2.0},
                {"ticker": "A", "reference_date": dates[20], "score": 1.0},
            ]
        )
        schedule = [
            {"signal_idx": 0, "signal_date": dates[0], "entry_idx": 1, "entry_date": dates[1], "exit_idx": 21, "exit_date": dates[21], "year": 2022},
            {"signal_idx": 20, "signal_date": dates[20], "entry_idx": 21, "entry_date": dates[21], "exit_idx": 41, "exit_date": dates[41], "year": 2022},
        ]
        sim = p3.simulate_20d_portfolio(panel, "score", schedule, price_lookup, dates.to_numpy(), top_n=2, side_fee=0.004)
        self.assertEqual(1, sim["execution_audit"]["skip_ara_total"])
        # Period 1 pays buy fee 0.004 only (held into period 2); Period 2 pays sell fee 0.004 only (final exit) -> total 0.8% across both periods!
        self.assertAlmostEqual(0.004, sim["periods"][0]["fee"], places=6)
        self.assertAlmostEqual(0.004, sim["periods"][1]["fee"], places=6)
        self.assertAlmostEqual(-0.004, sim["periods"][0]["net_return"], places=6)
        self.assertAlmostEqual(-0.004, sim["periods"][1]["net_return"], places=6)

    def test_gates_g1_to_g6_and_daily_mtm_drawdown(self) -> None:
        # Verify G6 rejects a strategy with daily MTM drawdown -40% even if period-end DD is -10%
        dates = pd.bdate_range("2023-01-02", periods=30)
        closes = np.full(30, 100.0)
        closes[10] = 58.0  # intra-period -42% crash before recovering to 100 on exit day 21!
        tbl = pd.DataFrame(
            {
                "open_raw": np.full(30, 100.0),
                "high_raw": np.full(30, 100.0),
                "low_raw": closes,
                "close_raw": closes,
                "open_adj": np.full(30, 100.0),
                "close_adj": closes,
                "jump_gt_35": np.zeros(30, dtype=bool),
            },
            index=dates,
        )
        panel = pd.DataFrame([{"ticker": "X", "reference_date": dates[0], "score": 1.0}])
        sched = [{"signal_idx": 0, "signal_date": dates[0], "entry_idx": 1, "entry_date": dates[1], "exit_idx": 21, "exit_date": dates[21], "year": 2023}]
        sim = p3.simulate_20d_portfolio(panel, "score", sched, {"X": tbl}, dates.to_numpy(), top_n=1, side_fee=0.004)
        self.assertLess(sim["max_drawdown_daily"], -0.40)
        self.assertGreater(sim["max_drawdown_period"], -0.05)

        # Synthetic 4-year gate test
        m_sim = {
            "periods": [{"signal_date": f"{y}-01-0{k}", "year": y, "net_return": 0.04} for y in (2023, 2024, 2025, 2026) for k in (1, 2, 3)],
            "positions": [{"signal_date": f"{y}-01-0{k}", "net_return": 0.04} for y in (2023, 2024, 2025, 2026) for k in (1, 2, 3)],
            "total_return": 0.50,
            "mean_period_net_return": 0.04,
            "max_drawdown_daily": -0.20,
            "max_drawdown_period": -0.15,
        }
        ew_sim = {"periods": [{"signal_date": f"{y}-01-0{k}", "year": y, "gross_return": 0.01} for y in (2023, 2024, 2025, 2026) for k in (1, 2, 3)]}
        mom_sim = {"periods": [{"signal_date": f"{y}-01-0{k}", "year": y, "net_return": 0.02} for y in (2023, 2024, 2025, 2026) for k in (1, 2, 3)]}
        rand_sim = {"_total_returns_array": np.linspace(0.0, 0.40, 1000), "_mean_period_returns_array": np.linspace(0.0, 0.02, 1000)}

        gates_pass = p3.evaluate_p3_gates(m_sim, ew_sim, mom_sim, rand_sim, min_positive_years=3)
        self.assertTrue(gates_pass["all_passed"])

        m_fail_dd = dict(m_sim, max_drawdown_daily=-0.36)
        gates_fail = p3.evaluate_p3_gates(m_fail_dd, ew_sim, mom_sim, rand_sim, min_positive_years=3)
        self.assertFalse(gates_fail["all_passed"])
        self.assertFalse(gates_fail["G6_max_drawdown_le_35pct"]["passed"])

    def test_day1_drawdown_from_initial_capital_and_non_lookahead_exit_fallback(self) -> None:
        dates = pd.bdate_range("2023-01-02", periods=30)
        # Stock drops -40% on Day 1 close and stays at 60 through exit, PLUS has NaN open on exit_date
        # -> must NOT retroactively skip entry at t+1 and must report daily max DD <= -0.40 from initial 1.0!
        opens = np.full(30, 100.0)
        closes = np.full(30, 60.0)
        closes[0] = 100.0
        opens[21] = float("nan")  # bad Yahoo open on exit_date -> must fall back to close_adj=60, NOT skip entry!
        tbl = pd.DataFrame(
            {
                "open_raw": opens,
                "high_raw": np.full(30, 100.0),
                "low_raw": closes,
                "close_raw": closes,
                "open_adj": opens,
                "close_adj": closes,
                "jump_gt_35": np.zeros(30, dtype=bool),
            },
            index=dates,
        )
        panel = pd.DataFrame([{"ticker": "X", "reference_date": dates[0], "score": 1.0}])
        sched = [{"signal_idx": 0, "signal_date": dates[0], "entry_idx": 1, "entry_date": dates[1], "exit_idx": 21, "exit_date": dates[21], "year": 2023}]
        sim = p3.simulate_20d_portfolio(panel, "score", sched, {"X": tbl}, dates.to_numpy(), top_n=1, side_fee=0.004)
        self.assertEqual(0, sim["execution_audit"]["skip_missing_entry_total"])
        self.assertEqual(1, sim["execution_audit"]["delayed_exit_total"])
        self.assertEqual(1, sim["execution_audit"]["n_positions"])
        self.assertLessEqual(sim["max_drawdown_daily"], -0.40)

    def test_leakage_2_shuffled_labels_synthetic_placebo(self) -> None:
        dates = pd.bdate_range("2018-01-02", periods=1350)
        ihsg = _make_ohlcv(dates, seed=7, close_start=6000.0, volume=100_000_000.0, vol=0.006)
        frames = {f"S{i:02d}": _make_ohlcv(dates, seed=200 + i, close_start=1000.0, volume=20_000_000.0, vol=0.012) for i in range(15)}
        res = p3.run_p3_study(ihsg, frames, mode="dev", eval_years=(2020, 2021, 2022), n_random=30, shuffle_labels_seed=999)
        self.assertTrue(all(f["shuffled_labels"] for f in res["walk_forward_folds"]))
        self.assertFalse(res["gates"]["all_passed"])
        self.assertLessEqual(res["gates"]["G1_excess_vs_ew_ci95"]["ci95_low"], 0.0)


if __name__ == "__main__":
    unittest.main()
