#!/usr/bin/env python3
"""Unit & regression tests for exit_engine.py and check_trailing_stop.py (Fase R2-A).

All tests are strictly offline (no network, no yfinance, no Telegram).
Covers Plan R2 §A.6 items 1-7 plus check_position SYNC_ALERT_CLOSE real-fill verification.
"""
from __future__ import annotations

import io
import sys
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from unittest.mock import patch

import pandas as pd

sys.path.insert(0, str(Path(__file__).parent))
import check_trailing_stop as cts  # noqa: E402
from exit_engine import evaluate_exit  # noqa: E402

FIXTURE_BRPT_CSV = Path(__file__).parent / "fixtures" / "brpt_20261019_20261021_15m.csv"


def make_15m_df(rows: list[tuple[str, float, float, float, float]]) -> pd.DataFrame:
    idx = pd.DatetimeIndex([pd.Timestamp(ts, tz="Asia/Jakarta") for ts, *_ in rows])
    return pd.DataFrame(
        [{"Open": o, "High": h, "Low": lo, "Close": c, "Volume": 1000} for _, o, h, lo, c in rows],
        index=idx,
    )


class ExitEngineTest(unittest.TestCase):
    def test_1_stop_loss_first_cannot_be_overwritten_by_future_rally_and_ts(self):
        """A.6 #1: SL hit first, then price rallies hard and pulls back -> must return stop_loss."""
        df = make_15m_df([
            ("2026-11-06 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-11-09 09:15", 99.0, 99.0, 95.5, 96.0),  # <= 96.5 SL
            ("2026-11-10 09:00", 110.0, 130.0, 110.0, 128.0),
            ("2026-11-10 09:15", 128.0, 128.0, 120.0, 124.0),  # future TS pullback
        ])
        res = evaluate_exit(df, "2026-11-06", 100.0, strategy="GABUNGAN")
        self.assertIsNotNone(res)
        self.assertEqual(res["result"], "stop_loss")
        self.assertEqual(res["exit_price"], 96.0)
        self.assertEqual(res["exit_at"], pd.Timestamp("2026-11-09 09:15", tz="Asia/Jakarta"))
        self.assertEqual(res["peak"], 100.0)

    def test_2_first_trailing_stop_wins_even_if_higher_peak_occurs_later(self):
        """A.6 #2: First TS pullback >= 2% after +2% activation exits immediately at bar Close."""
        df = make_15m_df([
            ("2026-10-19 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-10-20 09:00", 101.0, 104.0, 101.0, 103.5),  # peak=104 (+4% >= +2%)
            ("2026-10-20 09:15", 103.5, 103.5, 101.0, 101.5),  # pullback 2.40% >= 2% -> FIRST TS
            ("2026-10-21 09:00", 105.0, 125.0, 105.0, 124.0),  # later much higher peak
            ("2026-10-21 09:15", 124.0, 124.0, 118.0, 120.0),  # later TS at higher peak
        ])
        res = evaluate_exit(df, "2026-10-19", 100.0, strategy="GABUNGAN")
        self.assertIsNotNone(res)
        self.assertEqual(res["result"], "trailing_stop")
        self.assertEqual(res["exit_price"], 101.5)
        self.assertEqual(res["peak"], 104.0)
        self.assertEqual(res["exit_at"], pd.Timestamp("2026-10-20 09:15", tz="Asia/Jakarta"))

    def test_3_morning_gap_down_records_real_bar_price_not_nominal_sl(self):
        """A.6 #3: First bar of day opens at -6% (gap-down) -> exit_price is real fill (~-6%), not -3.5%."""
        # Case A: opens at 94 (-6%), closes at 95 (-5%, still <= 96.5) -> min(Open, Close) = 94.0
        df = make_15m_df([
            ("2026-10-19 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-10-20 09:00", 94.0, 96.0, 93.5, 95.0),
            ("2026-10-20 09:15", 95.0, 97.0, 95.0, 97.0),
        ])
        res = evaluate_exit(df, "2026-10-19", 100.0, strategy="GABUNGAN")
        self.assertIsNotNone(res)
        self.assertEqual(res["result"], "stop_loss")
        self.assertEqual(res["exit_price"], 94.0)
        self.assertAlmostEqual(res["unrealized_pct"], -0.06, places=6)

        # Case B: opens at 94 (-6%), closes even lower at 93 (-7%) -> min(Open, Close) = 93.0
        df2 = make_15m_df([
            ("2026-10-19 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-10-20 09:00", 94.0, 94.5, 92.5, 93.0),
        ])
        res2 = evaluate_exit(df2, "2026-10-19", 100.0, strategy="GABUNGAN")
        self.assertIsNotNone(res2)
        self.assertEqual(res2["exit_price"], 93.0)

    def test_4_ts_inactive_below_2pct_buffer_does_not_exit(self):
        """A.6 #4: Peak < +2% and price pulls back 2.5% from peak (still > SL) -> no exit."""
        df = make_15m_df([
            ("2026-11-24 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-11-25 09:00", 100.5, 101.8, 100.0, 101.0),  # +1.8% < +2.0%
            ("2026-11-25 11:00", 101.0, 101.0, 98.5, 99.0),  # pullback 2.75% from 101.8, > SL 96.5
        ])
        res = evaluate_exit(df, "2026-11-24", 100.0, strategy="GABUNGAN")
        self.assertIsNone(res)

    def test_5_entry_day_bars_ignored_for_peak_and_triggers(self):
        """A.6 #5: Huge spike or crash on entry_date itself is ignored for peak and exit triggers."""
        df = make_15m_df([
            ("2026-11-24 09:00", 110.0, 120.0, 90.0, 92.0),   # entry day crash/spike -> ignored
            ("2026-11-24 16:00", 100.0, 100.0, 100.0, 100.0),  # entry close
            ("2026-11-25 09:00", 100.0, 101.0, 99.0, 99.5),    # mild move day+1 -> no trigger
        ])
        res = evaluate_exit(df, "2026-11-24", 100.0, strategy="GABUNGAN")
        self.assertIsNone(res)

    def test_6_bottom_to_top_sl_3pct_and_pullback_2_5pct_after_plus_3pct(self):
        """A.6 #6: BOTTOM_TO_TOP uses SL -3.0% and pullback 2.5% once peak >= +3.0%."""
        # SL at -3.0% (97.0): Close=96.8 triggers SL (whereas GABUNGAN SL is 96.5)
        df_sl = make_15m_df([
            ("2026-11-24 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-11-25 09:15", 98.0, 98.5, 96.5, 96.8),
        ])
        res_sl = evaluate_exit(df_sl, "2026-11-24", 100.0, strategy="BOTTOM_TO_TOP")
        self.assertIsNotNone(res_sl)
        self.assertEqual(res_sl["result"], "stop_loss")
        self.assertEqual(res_sl["exit_price"], 96.8)
        self.assertIsNone(evaluate_exit(df_sl, "2026-11-24", 100.0, strategy="GABUNGAN"))

        # Peak = 104 (+4% >= +3%): pullback of 2.1% (to 101.8) does NOT exit for BOTTOM_TO_TOP (needs 2.5%),
        # then pullback of 2.6% (to 101.3) DOES exit.
        df_ts = make_15m_df([
            ("2026-11-24 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-11-25 09:00", 101.0, 104.0, 101.0, 103.5),
            ("2026-11-25 09:15", 103.5, 103.5, 101.5, 101.8),  # 2.115% pullback -> stays open
            ("2026-11-25 09:30", 101.8, 102.0, 101.0, 101.3),  # 2.596% pullback -> triggers TS
        ])
        res_ts = evaluate_exit(df_ts, "2026-11-24", 100.0, strategy="BOTTOM_TO_TOP")
        self.assertIsNotNone(res_ts)
        self.assertEqual(res_ts["result"], "trailing_stop")
        self.assertEqual(res_ts["exit_price"], 101.3)
        self.assertEqual(res_ts["pullback_thresh"], 0.025)

    def test_7_regression_real_brpt_759_oct_2026_15m_fixture(self):
        """A.6 #7: Real BRPT #759 15m bars (entry 2026-10-19 @ 1195).

        DB historically recorded trailing_stop @ 1479.80 (+23.83%) on 2026-10-27 using a future
        peak (1510 on Oct 21). Under chronological A.2 rules, on 2026-10-20 09:00 bar
        (Open=1195, High=1225, Close=1185 — which closes at 09:15 WIB), peak hits 1225
        (+2.51% >= +2.0% buffer) and Close 1185 pulls back 3.27% >= 2.0%, exiting immediately
        on Oct 20 morning at 1185 (-0.84%), NOT Oct 27 at 1479.80!
        """
        self.assertTrue(FIXTURE_BRPT_CSV.is_file(), f"Missing fixture: {FIXTURE_BRPT_CSV}")
        df = pd.read_csv(FIXTURE_BRPT_CSV, parse_dates=["bar_time"], index_col="bar_time")

        res = evaluate_exit(df, "2026-10-19", 1195.0, strategy="GABUNGAN")
        self.assertIsNotNone(res)
        self.assertEqual(res["result"], "trailing_stop")
        self.assertEqual(res["peak"], 1225.0)
        self.assertEqual(res["exit_price"], 1185.0)
        self.assertEqual(res["exit_at"], pd.Timestamp("2026-10-20 09:00:00", tz="Asia/Jakarta"))
        self.assertLess(res["unrealized_pct"], 0.0)
        self.assertNotEqual(res["exit_price"], 1479.80)

    def test_check_position_emits_real_fill_price_and_dry_run_sends_no_telegram(self):
        """check_position emits real gap-down fill price in SYNC_ALERT_CLOSE and respects dry_run."""
        df = make_15m_df([
            ("2026-10-19 16:00", 125.0, 125.0, 125.0, 125.0),
            ("2026-10-20 09:00", 117.0, 118.0, 116.0, 117.0),  # -6.4% gap-down (BUMI Oct 20)
        ])
        pos = {
            "ticker": "BUMI",
            "entry_date": "2026-10-19",
            "entry_price": 125.0,
            "strategy": "GABUNGAN",
        }
        buf = io.StringIO()
        with patch.object(cts, "fetch_15m_since", return_value=df), \
             patch.object(cts, "send_telegram_alert") as mock_tg, \
             redirect_stdout(buf):
            cts.check_position(pos, dry_run=True)

        mock_tg.assert_not_called()
        self.assertNotIn("alerted_sl_initial", pos)
        out = buf.getvalue()
        self.assertIn("SYNC_ALERT_CLOSE|BUMI|117.00|2026-10-20 09:00|stop_loss|GABUNGAN|2026-10-19", out)
        self.assertNotIn("|120.62|", out)

    def test_time_target_exit_when_max_hold_days_provided(self):
        """When max_hold_days=2 and no SL/TS triggers, exits at Close of last bar of day 2."""
        df = make_15m_df([
            ("2026-11-24 16:00", 100.0, 100.0, 100.0, 100.0),
            ("2026-11-25 09:00", 100.0, 101.0, 99.0, 100.5),
            ("2026-11-25 16:00", 100.5, 101.0, 100.0, 100.8),
            ("2026-11-26 09:00", 100.8, 101.5, 100.0, 101.0),
            ("2026-11-26 16:00", 101.0, 101.5, 100.5, 101.2),
            ("2026-11-27 09:00", 101.2, 105.0, 101.0, 104.0),  # day 3 should not be reached
        ])
        res = evaluate_exit(df, "2026-11-24", 100.0, strategy="GABUNGAN", max_hold_days=2)
        self.assertIsNotNone(res)
        self.assertEqual(res["result"], "time_target")
        self.assertEqual(res["exit_price"], 101.2)
        self.assertEqual(res["exit_at"], pd.Timestamp("2026-11-26 16:00", tz="Asia/Jakarta"))
        self.assertEqual(res["holding_days"], 2)


if __name__ == "__main__":
    unittest.main()
