#!/usr/bin/env python3
"""Self-checks R5: indikator, tanpa lookahead, pembersihan data, aturan keluar, likuiditas point-in-time."""
from __future__ import annotations

import sys
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))
from trend_market import add_market_indicators, run_strategy  # noqa: E402
from trend_stocks import clean_long, exit_reason, indicators  # noqa: E402


def _frame(close):
    close = pd.Series(close, dtype=float)
    return pd.DataFrame({"date": pd.bdate_range("2020-01-01", periods=len(close)), "open": close, "high": close + 1,
                         "low": close - 1, "close": close, "volume": 1_000_000.0})


def test_sma_donchian_values():
    out = add_market_indicators(_frame(np.arange(1, 221)))
    assert out.loc[199, "sma200"] == 100.5
    assert out.loc[199, "donchian_high100"] == 200.0
    assert out.loc[219, "sma50"] == 195.5


def test_market_signal_applied_from_t_plus_2_return():
    # sinyal True hanya di hari ke-5 -> posisi baru dapat return hari ke-7 (dibeli close hari ke-6)
    df = _frame([100, 101, 102, 103, 104, 105, 110, 111, 112, 113])
    df["sig"] = False
    df.loc[5:, "sig"] = True
    _, curve = run_strategy(df, "sig", "2020-01-01", "2030-01-01", fee=0.0)
    assert curve["position"].tolist()[:8] == [0, 0, 0, 0, 0, 0, 0, 1]


def test_clean_long_drops_spike_and_rescales_level_shift():
    log = []
    d = _frame([100, 100, 1000, 100, 100, 100, 40, 40, 40])  # spike-balik di idx2, lalu turun permanen -60% di idx6
    out = clean_long("TEST", d, log)
    actions = [x["action"] for x in log]
    assert "drop_spike" in actions and "rescale_before" in actions
    assert out["close"].pct_change().abs().max() < 0.35


def test_exit_rules_catastrophic_and_market_off():
    df = indicators(_frame(list(range(100, 330)) + [250]))
    j = len(df) - 1
    on = np.ones(len(df), dtype=bool)
    assert exit_reason(df, j, entry_price=300.0, peak=329.0, exit_mode="X1", on=on) == "catastrophic_-15%"
    on2 = on.copy()
    on2[j - 1] = False
    assert exit_reason(df, j, entry_price=200.0, peak=329.0, exit_mode="X1", on=on2) == "market_off"


def test_point_in_time_liquidity_excludes_today():
    df = indicators(_frame([10.0] * 30))
    df2 = indicators(pd.concat([_frame([10.0] * 29), _frame([10_000.0])], ignore_index=True).assign(
        date=pd.bdate_range("2020-01-01", periods=30)))
    assert df["liquidity20"].iloc[-1] == df2["liquidity20"].iloc[-1]  # lonjakan hari ini tidak ikut


if __name__ == "__main__":
    tests = [v for k, v in dict(globals()).items() if k.startswith("test_")]
    for t in tests:
        t()
    print(f"R5 tests: {len(tests)} passed")
