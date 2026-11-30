"""Unit tests for R1 rules.py & portfolio.py (§9 mandatory checks)."""
from __future__ import annotations

import pandas as pd
import pytest

from load_data import apply_price_adjustments
from portfolio import PortfolioConfig, simulate_portfolio
from rules import (
    RawSignal,
    apply_max_concurrent_cap,
    detect_signals_for_ticker,
    momentum_signals,
    rsi14_wilder,
    simulate_exit,
)


def _make_df(rows: list[tuple[str, float, float, float, float, float]]) -> pd.DataFrame:
    return pd.DataFrame(rows, columns=["date", "open", "high", "low", "close", "volume"])


def _flat_warmup(n: int = 25, px: float = 1000.0, vol: float = 1_000_000.0) -> list[tuple[str, float, float, float, float, float]]:
    dates = pd.bdate_range("2023-01-02", periods=n)
    return [(d.strftime("%Y-%m-%d"), px, px, px, px, vol) for d in dates]


def test_momentum_rsi_trigger_entry_and_warmup():
    dates = pd.bdate_range("2022-01-03", periods=153)
    closes = [100.0 + index for index in range(153)]
    df = pd.DataFrame({
        "date": dates.strftime("%Y-%m-%d"),
        "open": closes,
        "high": closes,
        "low": closes,
        "close": closes,
        "volume": 1_000_000.0,
    })
    rsi = rsi14_wilder(df["close"])
    assert rsi.iloc[-2] > 60.0

    signals = momentum_signals(
        "BUMI", df, "2022-01-03", "2022-12-31", threshold=60.0, warmup_bars=150,
    )
    assert len(signals) == 2
    assert signals[0].trigger_date == df.iloc[150]["date"]
    assert signals[0].entry_date == df.iloc[151]["date"]
    assert signals[0].entry_price == pytest.approx(df.iloc[151]["close"])
    assert signals[0].rsi14 > 60.0


def test_momentum_portfolio_uses_highest_rsi_priority():
    df = _make_df([
        ("2023-06-01", 100, 100, 100, 100, 1e8),
        ("2023-06-02", 100, 103, 99, 102, 1e8),
    ])
    low_rsi = RawSignal("BUMI", "2023-05-31", "2023-06-01", 0, 100.0, "momentum", 0, 0, 2e11, 61.0)
    high_rsi = RawSignal("DEWA", "2023-05-31", "2023-06-01", 0, 100.0, "momentum", 0, 0, 2e11, 70.0)
    result = simulate_portfolio(
        [low_rsi, high_rsi],
        {"BUMI": df, "DEWA": df},
        calendar_dates=["2023-06-01", "2023-06-02"],
        cfg=PortfolioConfig(max_slots=1, priority_mode="momentum_rsi"),
    )
    assert result["trades"].iloc[0]["ticker"] == "DEWA"


def test_trigger_ret2d_and_entry_t_plus_1():
    rows = _flat_warmup(22, 1000.0)
    # Day 22: drop -6% vs Day 20 -> ret_2d = -0.06 <= -0.05 -> trigger!
    # Day 23: close = 960 -> entry price MUST be 960 (t+1), not 940 (t)
    rows.append(("2023-02-01", 990.0, 995.0, 935.0, 940.0, 2_000_000.0))
    rows.append(("2023-02-02", 950.0, 970.0, 940.0, 960.0, 2_000_000.0))
    df = _make_df(rows)

    sigs = detect_signals_for_ticker("SMGR", df, use_drawdown_leg=False, trigger_start="2023-01-01", trigger_end="2023-12-31")
    assert len(sigs) == 1
    assert sigs[0].trigger_date == "2023-02-01"
    assert sigs[0].entry_date == "2023-02-02"
    assert sigs[0].entry_price == pytest.approx(960.0)
    assert sigs[0].signal_type == "ret2d"


def test_drawdown_leg_only_for_combined_tickers():
    rows = _flat_warmup(20, 1000.0)
    # Slow bleed -2%/day for 12 days -> never hits ret_2d <= -5%, but hits dd_20d <= -20%
    px = 1000.0
    for d in pd.bdate_range("2023-02-01", periods=14):
        px = round(px * 0.98, 2)
        rows.append((d.strftime("%Y-%m-%d"), px, px, px, px, 1_000_000.0))
    df = _make_df(rows)

    sigs_no_dd = detect_signals_for_ticker("SMGR", df, use_drawdown_leg=False, trigger_start="2023-01-01", trigger_end="2023-12-31")
    sigs_dd = detect_signals_for_ticker("BUMI", df, use_drawdown_leg=True, trigger_start="2023-01-01", trigger_end="2023-12-31")
    assert len(sigs_no_dd) == 0
    assert len(sigs_dd) >= 1
    assert all(s.signal_type == "drawdown" for s in sigs_dd)


def test_sl_gap_down_exits_at_open():
    # Entry at idx 0 @ 1000 -> STOP = 965. Next day gaps down to open=920!
    df = _make_df([
        ("2023-05-02", 1000, 1050, 990, 1000, 1e6),  # entry day (high 1050 MUST be ignored for peak!)
        ("2023-05-03", 920, 950, 910, 940, 1e6),     # gap down below 965
    ])
    ex = simulate_exit(df, entry_idx=0, mode="E-main")
    assert ex.result == "stop_loss"
    assert ex.exit_price == pytest.approx(920.0)
    assert ex.holding_days == 1


def test_trailing_stop_not_active_before_plus_2pct():
    # Entry = 1000, TS activation = 1020, SL = 965.
    # Day 1 hits high 1015 (+1.5% < +2%) -> peak=1015, NOT active.
    # Day 2 drops to low 980 (-3.45% from 1015, > 2% pullback, but > SL 965) -> MUST NOT trigger TS!
    # Day 3 hits high 1040 (+4% >= +2%) -> peak becomes 1040 (at end of Day 3).
    # Day 4 drops to low 1010 (<= 1040 * 0.98 = 1019.2) -> MUST trigger TS at 1019.2!
    df = _make_df([
        ("2023-05-02", 1000, 1000, 1000, 1000, 1e6),  # entry
        ("2023-05-03", 1005, 1015, 995, 1010, 1e6),   # peak 1015 (< 1020)
        ("2023-05-04", 1000, 1005, 980, 990, 1e6),    # pullback >2% from 1015, still > 965 -> stay open!
        ("2023-05-05", 1000, 1040, 995, 1035, 1e6),   # peak -> 1040 (activated!)
        ("2023-05-08", 1030, 1035, 1010, 1015, 1e6),  # low 1010 <= 1019.2 -> TS exit
    ])
    ex = simulate_exit(df, entry_idx=0, mode="E-main")
    assert ex.result == "trailing_stop"
    assert ex.exit_date == "2023-05-08"
    assert ex.exit_price == pytest.approx(1040.0 * 0.98)
    assert ex.holding_days == 4


def test_time_target_10_days_vs_enotime():
    rows = [("2023-05-01", 1000, 1000, 1000, 1000, 1e6)]
    for d in pd.bdate_range("2023-05-02", periods=15):
        rows.append((d.strftime("%Y-%m-%d"), 1005, 1010, 995, 1005, 1e6))
    df = _make_df(rows)

    ex_main = simulate_exit(df, entry_idx=0, mode="E-main", target_hold_days=10)
    ex_notime = simulate_exit(df, entry_idx=0, mode="E-notime")
    assert ex_main.result == "time_target"
    assert ex_main.holding_days == 10
    assert ex_notime.result == "end_of_data"
    assert ex_notime.holding_days == 15


def test_portfolio_lot_rounding_same_ticker_cap_and_fees():
    # Entry price = 770 -> 1 lot = 77,000. Slot = 6,000,000 -> floor(6M / 77,000) = 77 lots = 7,700 shares.
    # Gross buy = 5,929,000; buy fee (0.4%) = 23,716 -> total outflow = 5,952,716.
    # Next day exits at 800 -> gross sell = 6,160,000; sell fee (0.4%) = 24,640 -> proceeds = 6,135,360.
    # Duplicate signal on same ticker while open MUST be skipped (`skip_same_ticker`).
    df = _make_df([
        ("2023-06-01", 770, 770, 770, 770, 1e7),  # entry 1
        ("2023-06-02", 780, 810, 775, 800, 1e7),  # peak -> 810 (TS active); sig 2 arrives here while open!
        ("2023-06-05", 795, 800, 780, 785, 1e7),  # low 780 <= 810*0.98 = 793.8 -> TS exit at 793.8
    ])
    sig1 = RawSignal("GULA", "2023-05-31", "2023-06-01", 0, 770.0, "ret2d", -0.06, -0.08, 2e11)
    sig2 = RawSignal("GULA", "2023-06-01", "2023-06-02", 1, 800.0, "ret2d", -0.06, -0.08, 2e11)

    res = simulate_portfolio(
        [sig1, sig2],
        {"GULA": df},
        calendar_dates=["2023-06-01", "2023-06-02", "2023-06-05"],
        cfg=PortfolioConfig(initial_capital=18_000_000.0, max_slots=3, slot_size=6_000_000.0, round_trip_cost=0.008),
    )
    assert len(res["trades"]) == 1
    assert res["skip_counts"]["skip_same_ticker"] == 1
    tr = res["trades"].iloc[0]
    assert tr["shares"] == 7700
    assert tr["shares"] % 100 == 0
    assert tr["exit_price"] == pytest.approx(810.0 * 0.98)
    expected_net_ret = (810.0 * 0.98 / 770.0 - 1.0) - 0.008
    assert tr["net_ret"] == pytest.approx(expected_net_ret)
    # Cash never negative and matches exact fee accounting
    assert (res["equity_curve"]["cash"] >= 0).all()
    expected_final = 18_000_000.0 - (7700 * 770.0 * 1.004) + (7700 * (810.0 * 0.98) * 0.996)
    assert res["metrics"]["final_equity"] == pytest.approx(round(expected_final, 0))


def test_portfolio_cluster_cap_and_deterministic_priority():
    df_a = _make_df([("2023-06-01", 100, 100, 100, 100, 1e8), ("2023-06-02", 90, 95, 85, 90, 1e8)])
    df_b = _make_df([("2023-06-01", 200, 200, 200, 200, 1e8), ("2023-06-02", 180, 190, 175, 180, 1e8)])
    # Both BUMI & DEWA are in BAKRIE cluster. DEWA is `ganda`, so DEWA MUST win priority over BUMI (`ret2d`).
    s_bumi = RawSignal("BUMI", "2023-05-31", "2023-06-01", 0, 100.0, "ret2d", -0.10, -0.10, 2e11)
    s_dewa = RawSignal("DEWA", "2023-05-31", "2023-06-01", 0, 200.0, "ganda", -0.06, -0.22, 2e11)

    res = simulate_portfolio(
        [s_bumi, s_dewa],
        {"BUMI": df_a, "DEWA": df_b},
        calendar_dates=["2023-06-01", "2023-06-02"],
        cfg=PortfolioConfig(cluster_cap=1),
    )
    assert len(res["trades"]) == 1
    assert res["trades"].iloc[0]["ticker"] == "DEWA"
    assert res["skip_counts"]["skip_cluster"] == 1


def test_a1_max_concurrent_cap_per_ticker():
    """R1-B A1: max 3 concurrent open positions per ticker; 4th skipped until one closes."""
    recs = [
        {"id": 1, "ticker": "BUMI", "entry_date": "2026-10-10", "exit_date": "2026-10-15"},
        {"id": 2, "ticker": "BUMI", "entry_date": "2026-10-11", "exit_date": "2026-10-16"},
        {"id": 3, "ticker": "BUMI", "entry_date": "2026-10-12", "exit_date": "2026-10-17"},
        {"id": 4, "ticker": "BUMI", "entry_date": "2026-10-13", "exit_date": "2026-10-18"},  # 4th -> skipped!
        {"id": 5, "ticker": "DEWA", "entry_date": "2026-10-13", "exit_date": "2026-10-18"},  # different ticker -> kept
        {"id": 6, "ticker": "BUMI", "entry_date": "2026-10-15", "exit_date": "2026-10-20"},  # #1 closed on Oct 15 -> kept!
    ]
    acc, sk = apply_max_concurrent_cap(recs, max_concurrent_per_ticker=3)
    assert [r["id"] for r in acc] == [1, 2, 3, 5, 6]
    assert [r["id"] for r in sk] == [4]


def test_a2_three_daily_stop_loss_rules():
    """R1-B A2: D-low vs D-close vs D-mid produce distinct expected behaviors."""
    # Entry = 1000 -> SL = 965.0; SL*0.99 = 955.35.
    # Day 1: low = 960 (<= 965, > 955.35), close = 990 (> 965).
    # Day 2: high = 1040, low = 990, close = 1035 (peak -> 1040).
    # Day 3: low = 1010 (<= 1040*0.98=1019.2), close = 1015 -> TS exit.
    df = _make_df([
        ("2026-10-01", 1000, 1000, 1000, 1000, 1e6),
        ("2026-10-02", 995, 1000, 960, 990, 1e6),
        ("2026-10-05", 995, 1040, 990, 1035, 1e6),
        ("2026-10-06", 1030, 1035, 1010, 1015, 1e6),
    ])
    ex_low = simulate_exit(df, 0, mode="E-main", sl_rule="D-low")
    ex_close = simulate_exit(df, 0, mode="E-main", sl_rule="D-close")
    ex_mid = simulate_exit(df, 0, mode="E-main", sl_rule="D-mid")

    assert ex_low.result == "stop_loss"
    assert ex_low.exit_price == pytest.approx(965.0)

    assert ex_close.result == "trailing_stop"
    assert ex_close.exit_price == pytest.approx(1040.0 * 0.98)

    assert ex_mid.result == "trailing_stop"

    # Now Day 1 dips to 950 (<= 955.35) and closes at 970 (> 965) -> D-mid triggers at 955.35, D-close survives
    df2 = _make_df([
        ("2026-10-01", 1000, 1000, 1000, 1000, 1e6),
        ("2026-10-02", 995, 1000, 950, 970, 1e6),
        ("2026-10-05", 970, 980, 950, 955, 1e6),  # closes <= 965 -> D-close triggers at 955
    ])
    ex_mid2 = simulate_exit(df2, 0, mode="E-main", sl_rule="D-mid")
    ex_close2 = simulate_exit(df2, 0, mode="E-main", sl_rule="D-close")
    assert ex_mid2.result == "stop_loss"
    assert ex_mid2.exit_date == "2026-10-02"
    assert ex_mid2.exit_price == pytest.approx(965.0 * 0.99)
    assert ex_close2.result == "stop_loss"
    assert ex_close2.exit_date == "2026-10-05"
    assert ex_close2.exit_price == pytest.approx(955.0)


def test_a3_apply_price_adjustments():
    """R1-B A3: price_adjustments.json rules (drop_before, multiply_range, divide_before) work cleanly."""
    df = pd.DataFrame([
        {"ticker": "BNBR", "date": "2023-02-15", "open": 3800, "high": 3800, "low": 3800, "close": 3800, "volume": 0},
        {"ticker": "BNBR", "date": "2023-02-16", "open": 71, "high": 72, "low": 70, "close": 71, "volume": 1000},
        {"ticker": "ENRG", "date": "2026-08-12", "open": 950, "high": 990, "low": 940, "close": 980, "volume": 1000},
        {"ticker": "ENRG", "date": "2026-09-29", "open": 1355, "high": 1360, "low": 1280, "close": 1325, "volume": 1000},
        {"ticker": "ENRG", "date": "2026-09-30", "open": 989, "high": 997, "low": 967, "close": 997, "volume": 1000},
    ])
    rules = [
        {"ticker": "BNBR", "before_date": "2023-02-16", "factor": 1.0, "direction": "drop_before"},
        {"ticker": "ENRG", "start_date": "2026-08-11", "end_date": "2026-08-13", "factor": 1.336, "direction": "multiply_range"},
        {"ticker": "ENRG", "before_date": "2026-09-30", "factor": 1.354235, "direction": "divide_before"},
    ]
    out = apply_price_adjustments(df, adjustments=rules, write_cache=False)
    assert len(out[out["ticker"] == "BNBR"]) == 1
    enrg = out[out["ticker"] == "ENRG"].set_index("date")
    assert enrg.loc["2026-09-29", "close"] == pytest.approx(1325.0 / 1.354235, rel=1e-4)
    assert enrg.loc["2026-09-30", "close"] == pytest.approx(997.0)
    assert enrg.loc["2026-08-12", "close"] == pytest.approx(980.0 * 1.336 / 1.354235, rel=1e-4)
