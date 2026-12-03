#!/usr/bin/env python3
"""Strategi dengan aturan jual sendiri (pola uji maju, tanda manual) tidak boleh mendapat alert 2%/3,5%."""
import io
import sys
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from unittest.mock import patch

import pandas as pd

sys.path.insert(0, str(Path(__file__).parent))
import check_trailing_stop as cts
import telegram_commands as tc


def crash_df() -> pd.DataFrame:
    """Naik 5% lalu jatuh 8%: aturan 2%/3,5% pasti bunyi."""
    idx = pd.DatetimeIndex([pd.Timestamp(t, tz="Asia/Jakarta") for t in
                            ("2026-12-02 15:45", "2026-12-03 09:00", "2026-12-03 09:15")])
    rows = [(100, 100, 100, 100), (100, 105, 100, 105), (104, 104, 92, 92)]
    return pd.DataFrame([{"Open": o, "High": h, "Low": l, "Close": c, "Volume": 1} for o, h, l, c in rows], index=idx)


def run_check(strategy: str) -> tuple[str, dict, int]:
    position = {"ticker": "XTST", "entry_date": "2026-12-02", "entry_price": 100, "strategy": strategy}
    out = io.StringIO()
    with patch.object(cts, "fetch_15m_since", return_value=crash_df()), \
            patch.object(cts, "send_telegram_alert") as send, redirect_stdout(out):
        cts.check_position(position)
    return out.getvalue(), position, send.call_count


class OwnExitRuleTest(unittest.TestCase):
    def test_own_rule_strategies_get_no_alert_no_sync_close_and_no_flags(self):
        for strategy in ("POLA_HIJAU_KUAT", "POLA_JENUH_JUAL", "TANDA_MANUAL_MAJU"):
            output, position, sent = run_check(strategy)
            self.assertEqual(sent, 0, strategy)
            self.assertNotIn("SYNC_ALERT_CLOSE", output)
            self.assertEqual(set(position), {"ticker", "entry_date", "entry_price", "strategy"})

    def test_regular_strategy_still_alerts(self):
        output, _, sent = run_check("GABUNGAN")
        self.assertGreater(sent, 0)
        self.assertIn("SYNC_ALERT_CLOSE", output)

    def test_status_shows_own_rule_instead_of_two_percent_stop(self):
        positions = [{"ticker": "XTST", "entry_date": "2026-12-02", "entry_price": 100, "strategy": "POLA_HIJAU_KUAT"}]
        with patch.object(tc, "fetch_15m_since", return_value=crash_df()):
            text = tc.format_status(positions)
        self.assertIn("tahan 20 hari bursa", text)
        self.assertIn("Rp92", text)
        self.assertNotIn("Stop Rp", text)


if __name__ == "__main__":
    unittest.main()
