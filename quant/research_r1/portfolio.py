"""Rp18,000,000 retail account portfolio simulator (§5.5 & §5.6) + full metrics (§6.4).

- Tracks daily cash & mark-to-market equity without margin.
- Default: 3 slots x Rp6,000,000 fixed (no slot compounding; optional compounding=True variant).
- IDX lot rounding = 100 shares.
- Max 1 concurrent open position per ticker (`skip_same_ticker`).
- Optional cluster cap = 1 (`skip_cluster`), using exact CLUSTERS map from research_ff1.
- Deterministic priority on same entry day: (1) `ganda` first, (2) most negative `ret_2d`, (3) ticker A-Z.
- Round-trip cost default = 0.8% (0.4% buy + 0.4% sell).
"""
from __future__ import annotations

import math
from dataclasses import dataclass
from typing import Any

import numpy as np
import pandas as pd

from rules import ExitResult, RawSignal, group_episodes, simulate_exit

# Copied verbatim from quant/drawdown_bounce_tracker/research_ff1_sizing_breadth_cluster.py (§5.5)
CLUSTERS: dict[str, str] = {
    "BUMI": "BAKRIE",
    "DEWA": "BAKRIE",
    "ENRG": "BAKRIE",
    "BRMS": "BAKRIE",
    "BRPT": "BARITO",
    "BREN": "BARITO",
    "CUAN": "BARITO",
    "TPIA": "BARITO",
    "PTRO": "BARITO_ENERGY",
    "RAJA": "HAPSORO_ENERGY",
    "BBCA": "BIG_BANKS",
    "BBRI": "BIG_BANKS",
    "BMRI": "BIG_BANKS",
    "BBNI": "BIG_BANKS",
    "SMGR": "CEMENT",
    "INTP": "CEMENT",
}


def get_cluster(ticker: str) -> str:
    return CLUSTERS.get(ticker, ticker)


@dataclass
class PortfolioConfig:
    initial_capital: float = 18_000_000.0
    max_slots: int = 3
    slot_size: float = 6_000_000.0
    compounding: bool = False
    cluster_cap: int | None = None  # None = off (default), 1 = max 1 per conglomerate cluster
    round_trip_cost: float = 0.008  # 0.4% buy + 0.4% sell
    lot_size: int = 100
    exit_mode: str = "E-main"
    sl_rule: str = "D-low"
    sl_pct: float = 0.035
    ts_act_pct: float = 0.02
    ts_pullback_pct: float = 0.02
    target_hold_days: int = 10
    priority_mode: str = "gabungan"


def simulate_portfolio(
    signals: list[RawSignal],
    ticker_dfs: dict[str, pd.DataFrame],
    calendar_dates: list[str],
    cfg: PortfolioConfig | None = None,
    max_exit_date: str | None = None,
) -> dict[str, Any]:
    """Run chronological daily simulation on `calendar_dates`."""
    cfg = cfg or PortfolioConfig()
    buy_fee = cfg.round_trip_cost / 2.0
    sell_fee = cfg.round_trip_cost / 2.0

    # Pre-build fast close lookup per ticker for mark-to-market daily equity
    close_maps: dict[str, dict[str, float]] = {}
    for tk, g in ticker_dfs.items():
        close_maps[tk] = dict(zip(g["date"].tolist(), g["close"].astype(float).tolist()))

    # Group signals by entry_date and sort deterministically (§5.5)
    sigs_by_entry: dict[str, list[RawSignal]] = {}
    for s in signals:
        sigs_by_entry.setdefault(s.entry_date, []).append(s)
    for dt in sigs_by_entry:
        if cfg.priority_mode == "momentum_rsi":
            sigs_by_entry[dt].sort(key=lambda s: (-s.rsi14, s.ticker))
        else:
            sigs_by_entry[dt].sort(
                key=lambda s: (0 if s.signal_type == "ganda" else 1, s.ret_2d, s.ticker)
            )

    cash = float(cfg.initial_capital)
    open_positions: list[dict[str, Any]] = []
    closed_trades: list[dict[str, Any]] = []
    skip_counts = {
        "skip_same_ticker": 0,
        "skip_cluster": 0,
        "skip_slots_full": 0,
        "skip_cash": 0,
    }

    last_known_price: dict[str, float] = {}
    equity_rows: list[dict[str, Any]] = []

    # Ensure calendar spans through all potential exits of entered signals
    all_dates = sorted(set(calendar_dates))

    for dt in all_dates:
        # 1. Process exits whose exit_date <= dt BEFORE close entries on dt
        still_open: list[dict[str, Any]] = []
        for pos in open_positions:
            if pos["exit_date"] <= dt:
                gross_sell = pos["shares"] * pos["exit_price"]
                sell_cost = gross_sell * sell_fee
                net_proceeds = gross_sell - sell_cost
                cash += net_proceeds
                pnl_rp = net_proceeds - pos["total_buy_outflow"]
                # Net return per §5.6: (exit/entry - 1) - round_trip_cost
                net_ret = (pos["exit_price"] / pos["entry_price"] - 1.0) - cfg.round_trip_cost
                closed_trades.append(
                    {
                        "ticker": pos["ticker"],
                        "cluster": get_cluster(pos["ticker"]),
                        "trigger_date": pos["trigger_date"],
                        "entry_date": pos["entry_date"],
                        "exit_date": pos["exit_date"],
                        "signal_type": pos["signal_type"],
                        "entry_price": pos["entry_price"],
                        "exit_price": pos["exit_price"],
                        "shares": pos["shares"],
                        "position_value": pos["gross_buy"],
                        "buy_cost": pos["buy_cost"],
                        "sell_cost": sell_cost,
                        "result": pos["result"],
                        "holding_days": pos["holding_days"],
                        "gross_ret": pos["gross_ret"],
                        "net_ret": net_ret,
                        "pnl_rp": pnl_rp,
                        "mfe_pct": pos["mfe_pct"],
                        "mae_pct": pos["mae_pct"],
                    }
                )
            else:
                still_open.append(pos)
        open_positions = still_open

        # Update last known prices for open positions
        for pos in open_positions:
            tk = pos["ticker"]
            if dt in close_maps.get(tk, {}):
                last_known_price[tk] = close_maps[tk][dt]

        # 2. Process entries scheduled at close of dt
        day_sigs = sigs_by_entry.get(dt, [])
        if day_sigs:
            # Compute current equity if compounding mode is active
            open_mtm = sum(
                p["shares"] * last_known_price.get(p["ticker"], p["entry_price"])
                for p in open_positions
            )
            current_equity = cash + open_mtm

            for sig in day_sigs:
                open_tickers = {p["ticker"] for p in open_positions}
                if sig.ticker in open_tickers:
                    skip_counts["skip_same_ticker"] += 1
                    continue

                if cfg.cluster_cap is not None:
                    sig_cl = get_cluster(sig.ticker)
                    cl_count = sum(1 for p in open_positions if get_cluster(p["ticker"]) == sig_cl)
                    if cl_count >= cfg.cluster_cap:
                        skip_counts["skip_cluster"] += 1
                        continue

                if len(open_positions) >= cfg.max_slots:
                    skip_counts["skip_slots_full"] += 1
                    continue

                target_alloc = (current_equity / cfg.max_slots) if cfg.compounding else cfg.slot_size
                budget = min(target_alloc, cash)
                # Ensure gross_buy + buy_fee <= cash (never go negative)
                lot_cost_gross = sig.entry_price * cfg.lot_size
                lots = int(math.floor(budget / lot_cost_gross)) if lot_cost_gross > 0 else 0
                while lots > 0 and (lots * lot_cost_gross * (1.0 + buy_fee)) > cash + 1e-6:
                    lots -= 1

                if lots < 1:
                    skip_counts["skip_cash"] += 1
                    continue

                shares = lots * cfg.lot_size
                gross_buy = shares * sig.entry_price
                buy_cost = gross_buy * buy_fee
                total_buy_outflow = gross_buy + buy_cost
                cash -= total_buy_outflow

                ex: ExitResult = simulate_exit(
                    ticker_dfs[sig.ticker],
                    sig.entry_idx,
                    mode=cfg.exit_mode,
                    sl_pct=cfg.sl_pct,
                    ts_act_pct=cfg.ts_act_pct,
                    ts_pullback_pct=cfg.ts_pullback_pct,
                    target_hold_days=cfg.target_hold_days,
                    max_exit_date=max_exit_date,
                    sl_rule=cfg.sl_rule,
                )

                last_known_price[sig.ticker] = sig.entry_price
                open_positions.append(
                    {
                        "ticker": sig.ticker,
                        "trigger_date": sig.trigger_date,
                        "entry_date": sig.entry_date,
                        "entry_price": sig.entry_price,
                        "signal_type": sig.signal_type,
                        "shares": shares,
                        "gross_buy": gross_buy,
                        "buy_cost": buy_cost,
                        "total_buy_outflow": total_buy_outflow,
                        "exit_date": ex.exit_date,
                        "exit_price": ex.exit_price,
                        "result": ex.result,
                        "holding_days": ex.holding_days,
                        "gross_ret": ex.gross_ret,
                        "mfe_pct": ex.mfe_pct,
                        "mae_pct": ex.mae_pct,
                    }
                )

        # 3. Record end-of-day mark-to-market equity
        invested_mtm = 0.0
        for pos in open_positions:
            tk = pos["ticker"]
            px = close_maps.get(tk, {}).get(dt, last_known_price.get(tk, pos["entry_price"]))
            last_known_price[tk] = px
            invested_mtm += pos["shares"] * px

        equity_rows.append(
            {
                "date": dt,
                "cash": cash,
                "invested_mtm": invested_mtm,
                "equity": cash + invested_mtm,
                "n_open": len(open_positions),
            }
        )

    # Flush any still-open positions whose exit_date fell after last calendar_date (defensive)
    for pos in open_positions:
        gross_sell = pos["shares"] * pos["exit_price"]
        sell_cost = gross_sell * sell_fee
        net_proceeds = gross_sell - sell_cost
        cash += net_proceeds
        pnl_rp = net_proceeds - pos["total_buy_outflow"]
        net_ret = (pos["exit_price"] / pos["entry_price"] - 1.0) - cfg.round_trip_cost
        closed_trades.append(
            {
                "ticker": pos["ticker"],
                "cluster": get_cluster(pos["ticker"]),
                "trigger_date": pos["trigger_date"],
                "entry_date": pos["entry_date"],
                "exit_date": pos["exit_date"],
                "signal_type": pos["signal_type"],
                "entry_price": pos["entry_price"],
                "exit_price": pos["exit_price"],
                "shares": pos["shares"],
                "position_value": pos["gross_buy"],
                "buy_cost": pos["buy_cost"],
                "sell_cost": sell_cost,
                "result": pos["result"],
                "holding_days": pos["holding_days"],
                "gross_ret": pos["gross_ret"],
                "net_ret": net_ret,
                "pnl_rp": pnl_rp,
                "mfe_pct": pos["mfe_pct"],
                "mae_pct": pos["mae_pct"],
            }
        )

    trades_df = pd.DataFrame(closed_trades)
    equity_df = pd.DataFrame(equity_rows)
    metrics = compute_portfolio_metrics(trades_df, equity_df, cfg.initial_capital, skip_counts)
    return {
        "trades": trades_df,
        "equity_curve": equity_df,
        "metrics": metrics,
        "skip_counts": skip_counts,
    }


def compute_portfolio_metrics(
    trades_df: pd.DataFrame,
    equity_df: pd.DataFrame,
    initial_capital: float,
    skip_counts: dict[str, int],
) -> dict[str, Any]:
    """Compute all mandatory §6.4 metrics."""
    n = len(trades_df)
    if n == 0 or equity_df.empty:
        return {
            "n_trades": 0,
            "win_rate_pct": 0.0,
            "avg_net_ret_pct": 0.0,
            "median_net_ret_pct": 0.0,
            "profit_factor": 0.0,
            "expectancy_rp": 0.0,
            "final_equity": initial_capital,
            "total_return_pct": 0.0,
            "cagr_pct": 0.0,
            "max_dd_pct": 0.0,
            "max_dd_rp": 0.0,
            "calmar": 0.0,
            "sharpe_daily": 0.0,
            "max_losing_streak": 0,
            "max_underwater_days": 0,
            "avg_hold_days": 0.0,
            "exit_dist": {},
            "skip_counts": skip_counts,
            "annual_returns": {},
            "by_ticker": [],
            "by_cluster": [],
            "by_signal_type": [],
            "episodes": {},
            "concentration": {},
        }

    wins = trades_df[trades_df["pnl_rp"] > 0]
    losses = trades_df[trades_df["pnl_rp"] <= 0]
    gross_profit = float(wins["pnl_rp"].sum())
    gross_loss = float(abs(losses["pnl_rp"].sum()))
    pf = gross_profit / gross_loss if gross_loss > 0 else (99.99 if gross_profit > 0 else 0.0)

    # Longest losing streak (chronological by exit_date, entry_date)
    ordered = trades_df.sort_values(["exit_date", "entry_date"]).reset_index(drop=True)
    max_streak = 0
    cur_streak = 0
    for pnl in ordered["pnl_rp"].tolist():
        if pnl <= 0:
            cur_streak += 1
            max_streak = max(max_streak, cur_streak)
        else:
            cur_streak = 0

    # Equity curve metrics
    eq = equity_df["equity"].to_numpy(dtype=float)
    dates = pd.to_datetime(equity_df["date"])
    final_equity = float(eq[-1])
    total_ret = final_equity / initial_capital - 1.0

    days_span = max(1, (dates.iloc[-1] - dates.iloc[0]).days)
    years_span = days_span / 365.25
    cagr = ((final_equity / initial_capital) ** (1.0 / years_span) - 1.0) if (final_equity > 0 and years_span > 0) else -1.0

    running_peak = np.maximum.accumulate(eq)
    dd_rp_series = eq - running_peak
    dd_pct_series = eq / running_peak - 1.0
    max_dd_pct = float(dd_pct_series.min()) * 100.0  # negative
    max_dd_rp = float(dd_rp_series.min())  # negative
    calmar = (cagr * 100.0) / abs(max_dd_pct) if max_dd_pct < 0 else 0.0

    daily_ret = pd.Series(eq).pct_change().dropna()
    sharpe = float((daily_ret.mean() / daily_ret.std(ddof=1)) * np.sqrt(252.0)) if (len(daily_ret) > 1 and daily_ret.std(ddof=1) > 0) else 0.0

    # Longest time underwater (calendar days between peak date and recovery/end)
    max_uw_days = 0
    peak_val = eq[0]
    peak_dt = dates.iloc[0]
    for idx_e in range(len(eq)):
        if eq[idx_e] >= peak_val:
            peak_val = eq[idx_e]
            peak_dt = dates.iloc[idx_e]
        else:
            uw = (dates.iloc[idx_e] - peak_dt).days
            if uw > max_uw_days:
                max_uw_days = uw

    # Annual account returns (start equity of year -> end equity of year)
    eq_df_yr = equity_df.copy()
    eq_df_yr["year"] = eq_df_yr["date"].str.slice(0, 4)
    annual_returns: dict[str, dict[str, Any]] = {}
    prev_end_eq = initial_capital
    for yr, grp in eq_df_yr.groupby("year", sort=True):
        end_eq = float(grp["equity"].iloc[-1])
        yr_ret_pct = (end_eq / prev_end_eq - 1.0) * 100.0 if prev_end_eq > 0 else 0.0
        yr_trades = trades_df[trades_df["entry_date"].str.startswith(yr)]
        yr_wins = yr_trades[yr_trades["pnl_rp"] > 0]
        yr_losses = yr_trades[yr_trades["pnl_rp"] <= 0]
        yr_gp = float(yr_wins["pnl_rp"].sum())
        yr_gl = float(abs(yr_losses["pnl_rp"].sum()))
        yr_pf = yr_gp / yr_gl if yr_gl > 0 else (99.99 if yr_gp > 0 else 0.0)
        annual_returns[yr] = {
            "start_equity": round(prev_end_eq, 0),
            "end_equity": round(end_eq, 0),
            "return_pct": round(yr_ret_pct, 2),
            "pnl_rp": round(end_eq - prev_end_eq, 0),
            "n_trades": len(yr_trades),
            "win_rate_pct": round(len(yr_wins) / len(yr_trades) * 100.0, 1) if len(yr_trades) else 0.0,
            "pf": round(yr_pf, 2),
        }
        prev_end_eq = end_eq

    # Breakdowns
    def _group_stats(col: str) -> list[dict[str, Any]]:
        out = []
        for k, grp in trades_df.groupby(col, sort=True):
            gw = float(grp.loc[grp["pnl_rp"] > 0, "pnl_rp"].sum())
            gl = float(abs(grp.loc[grp["pnl_rp"] <= 0, "pnl_rp"].sum()))
            out.append(
                {
                    col: k,
                    "n_trades": len(grp),
                    "win_rate_pct": round(float((grp["pnl_rp"] > 0).mean() * 100.0), 1),
                    "avg_net_ret_pct": round(float(grp["net_ret"].mean() * 100.0), 2),
                    "median_net_ret_pct": round(float(grp["net_ret"].median() * 100.0), 2),
                    "pf": round(gw / gl, 2) if gl > 0 else (99.99 if gw > 0 else 0.0),
                    "total_pnl_rp": round(float(grp["pnl_rp"].sum()), 0),
                }
            )
        return sorted(out, key=lambda r: r["total_pnl_rp"], reverse=True)

    by_ticker = _group_stats("ticker")
    by_cluster = _group_stats("cluster")
    by_signal_type = _group_stats("signal_type")

    # Concentration: % of net profit from top 3 tickers & top 5 trades
    total_net_pnl = float(trades_df["pnl_rp"].sum())
    top3_tickers = by_ticker[:3]
    top3_pnl = sum(r["total_pnl_rp"] for r in top3_tickers)
    top5_trades_pnl = float(trades_df.nlargest(5, "pnl_rp")["pnl_rp"].sum())
    concentration = {
        "top3_tickers": [(r["ticker"], r["total_pnl_rp"]) for r in top3_tickers],
        "top3_tickers_pnl_rp": round(top3_pnl, 0),
        "top3_tickers_share_pct": round(top3_pnl / total_net_pnl * 100.0, 1) if total_net_pnl > 0 else None,
        "top5_trades_pnl_rp": round(top5_trades_pnl, 0),
        "top5_trades_share_pct": round(top5_trades_pnl / total_net_pnl * 100.0, 1) if total_net_pnl > 0 else None,
    }

    ep_df = group_episodes(trades_df, gap_calendar_days=15)
    ep_summary = {
        "n_episodes": len(ep_df),
        "episode_win_rate_pct": round(float((ep_df["avg_net_ret"] > 0).mean() * 100.0), 1) if len(ep_df) else 0.0,
        "episode_avg_net_ret_pct": round(float(ep_df["avg_net_ret"].mean() * 100.0), 2) if len(ep_df) else 0.0,
        "episode_median_net_ret_pct": round(float(ep_df["avg_net_ret"].median() * 100.0), 2) if len(ep_df) else 0.0,
    }

    return {
        "n_trades": n,
        "wins": len(wins),
        "losses": len(losses),
        "win_rate_pct": round(len(wins) / n * 100.0, 1),
        "avg_net_ret_pct": round(float(trades_df["net_ret"].mean() * 100.0), 2),
        "median_net_ret_pct": round(float(trades_df["net_ret"].median() * 100.0), 2),
        "profit_factor": round(pf, 2),
        "expectancy_rp": round(total_net_pnl / n, 0),
        "total_pnl_rp": round(total_net_pnl, 0),
        "final_equity": round(final_equity, 0),
        "total_return_pct": round(total_ret * 100.0, 2),
        "cagr_pct": round(cagr * 100.0, 2),
        "max_dd_pct": round(max_dd_pct, 2),
        "max_dd_rp": round(max_dd_rp, 0),
        "calmar": round(calmar, 2),
        "sharpe_daily": round(sharpe, 2),
        "max_losing_streak": max_streak,
        "max_underwater_days": max_uw_days,
        "avg_hold_days": round(float(trades_df["holding_days"].mean()), 2),
        "exit_dist": trades_df["result"].value_counts().to_dict(),
        "skip_counts": skip_counts,
        "annual_returns": annual_returns,
        "by_ticker": by_ticker,
        "by_cluster": by_cluster,
        "by_signal_type": by_signal_type,
        "episodes": ep_summary,
        "concentration": concentration,
    }
