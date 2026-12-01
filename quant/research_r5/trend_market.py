#!/usr/bin/env python3
"""R5 Part A: locked market-trend definitions and IHSG backtest."""
from __future__ import annotations

import json
import math
from pathlib import Path

import numpy as np
import pandas as pd

try:
    from PIL import Image, ImageDraw
except ImportError:  # pragma: no cover - report still works without PNG support
    Image = ImageDraw = None

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "output" / "research_r5"
STATIC_IHSG = ROOT / "data" / "stocks" / "IHSG.csv"
CACHE_IHSG = ROOT / "quant" / "research_r1" / "cache" / "ihsg_daily.csv"
PERIODS = {
    "A-DISC": ("2001-01-02", "2012-12-31"),
    "A-VAL1": ("2013-01-01", "2020-12-31"),
    "A-VAL2": ("2021-01-01", "2026-11-30"),
}


def load_ihsg() -> pd.DataFrame:
    static = pd.read_csv(STATIC_IHSG)
    static = static.rename(
        columns={"Date": "date", "Open": "open", "High": "high", "Low": "low", "Close": "close", "Volume": "volume"}
    )[["date", "open", "high", "low", "close", "volume"]]
    frames = [static]
    if CACHE_IHSG.exists():
        frames.append(pd.read_csv(CACHE_IHSG))
    df = pd.concat(frames, ignore_index=True)
    df["date"] = pd.to_datetime(df["date"])
    for col in ["open", "high", "low", "close", "volume"]:
        df[col] = pd.to_numeric(df[col], errors="coerce")
    return df.dropna(subset=["date", "close"]).drop_duplicates("date", keep="last").sort_values("date").reset_index(drop=True)


def sma(series: pd.Series, window: int) -> pd.Series:
    return series.rolling(window, min_periods=window).mean()


def true_range(df: pd.DataFrame) -> pd.Series:
    previous = df["close"].shift(1)
    return pd.concat([df["high"] - df["low"], (df["high"] - previous).abs(), (df["low"] - previous).abs()], axis=1).max(axis=1)


def atr(df: pd.DataFrame, window: int = 20) -> pd.Series:
    return true_range(df).rolling(window, min_periods=window).mean()


def add_market_indicators(df: pd.DataFrame) -> pd.DataFrame:
    out = df.copy()
    out["sma50"] = sma(out["close"], 50)
    out["sma200"] = sma(out["close"], 200)
    out["mom126"] = out["close"] / out["close"].shift(126) - 1
    out["donchian_high100"] = out["close"].rolling(100, min_periods=100).max()
    out["donchian_low50"] = out["close"].rolling(50, min_periods=50).min()
    out["ma200_up"] = out["close"] > out["sma200"]
    out["ma50_gt_ma200"] = out["sma50"] > out["sma200"]
    out["mom6m_positive"] = out["mom126"] > 0
    breakout = out["close"] >= out["donchian_high100"]
    breakdown = out["close"] <= out["donchian_low50"]
    state = []
    active = False
    for up, down in zip(breakout.fillna(False), breakdown.fillna(False)):
        if down:
            active = False
        elif up:
            active = True
        state.append(active)
    out["donchian"] = pd.Series(state, index=out.index).where(out["donchian_high100"].notna(), np.nan)
    out["two_of_three"] = out[["ma200_up", "ma50_gt_ma200", "mom6m_positive"]].sum(axis=1, min_count=3) >= 2
    return out


def max_drawdown(equity: pd.Series) -> float:
    drawdown = equity / equity.cummax() - 1
    return float(drawdown.min())


def metrics(returns: pd.Series, equity: pd.Series, benchmark: pd.Series, positions: pd.Series, trades: int) -> dict:
    n = max(len(returns), 1)
    total = float(equity.iloc[-1] - 1)
    years = n / 252
    cagr = float(equity.iloc[-1] ** (1 / years) - 1) if equity.iloc[-1] > 0 and years > 0 else -1.0
    dd = max_drawdown(equity)
    return {
        "cagr": cagr,
        "max_dd": dd,
        "calmar": cagr / abs(dd) if dd < 0 else float("inf"),
        "sharpe_daily": float(returns.mean() / returns.std() * math.sqrt(252)) if returns.std() else 0.0,
        "total_return": total,
        "buy_hold_return": float(benchmark.iloc[-1] - 1),
        "pct_time_in_market": float(positions.mean()),
        "switches": int(trades),
        "switches_per_year": float(trades / years) if years else 0.0,
        "days": n,
    }


def run_strategy(df: pd.DataFrame, signal_col: str, start: str, end: str, cash_rate: float = 0.0, fee: float = 0.004) -> tuple[dict, pd.DataFrame]:
    period = df[(df["date"] >= start) & (df["date"] <= end)].copy()
    signal = period[signal_col].fillna(False).astype(bool)
    # Sinyal dihitung di close t, posisi dibuka di close t+1 -> return pertama yang didapat adalah
    # hari t+2 (amandemen R5: "berlaku mulai close t+1"). Versi awal memakai shift(1) = eksekusi di
    # close yang sama dengan sinyal (lookahead kecil); diperbaiki sebelum hasil Part B dilihat.
    positions = signal.shift(2, fill_value=False).astype(int)
    index_returns = period["close"].pct_change().fillna(0.0)
    cash_daily = (1 + cash_rate) ** (1 / 252) - 1
    switches = positions.diff().abs().fillna(0)
    returns = np.where(positions == 1, index_returns, cash_daily) - switches * fee
    returns = pd.Series(returns, index=period.index)
    equity = (1 + returns).cumprod()
    benchmark = (1 + index_returns).cumprod()
    result = period[["date", "close"]].copy()
    result["position"] = positions.to_numpy()
    result["strategy_equity"] = equity.to_numpy()
    result["buy_hold_equity"] = benchmark.to_numpy()
    return metrics(returns, equity, benchmark, positions, int(switches.sum())), result


DEFINITION_COLUMNS = {
    "MA200": "ma200_up",
    "MA50>MA200": "ma50_gt_ma200",
    "MOM126": "mom6m_positive",
    "DONCHIAN100_50": "donchian",
    "TWO_OF_THREE": "two_of_three",
}


def run() -> dict:
    OUT.mkdir(parents=True, exist_ok=True)
    df = add_market_indicators(load_ihsg())
    defs = DEFINITION_COLUMNS
    rows = []
    curves = {}
    for period, (start, end) in PERIODS.items():
        for name, col in defs.items():
            m, curve = run_strategy(df, col, start, end)
            rows.append({"period": period, "definition": name, **m})
            if name == "MA200" or (period == "A-VAL2" and name in {"MA200", "TWO_OF_THREE"}):
                curves[f"{period}_{name}"] = curve
    summary = pd.DataFrame(rows)
    summary.to_csv(OUT / "part_a_metrics.csv", index=False)
    disc = summary[summary.period == "A-DISC"].sort_values(["calmar", "cagr"], ascending=False)
    selected = str(disc.iloc[0].definition)
    val = summary[summary.definition == selected].set_index("period")
    # Pembanding gate = BELI-DIAMKAN IHSG (A.5). Versi awal tanpa sengaja membandingkan dengan
    # baris strategi MA200; diperbaiki.
    bh_rows = []
    for period, (start, end) in PERIODS.items():
        p = df[(df["date"] >= start) & (df["date"] <= end)]
        r = p["close"].pct_change().fillna(0.0)
        eq = (1 + r).cumprod()
        m = metrics(r, eq, eq, pd.Series(1, index=p.index), 0)
        bh_rows.append({"period": period, "definition": "BUY_HOLD", **m})
    bh = pd.DataFrame(bh_rows).set_index("period")
    summary = pd.concat([summary, bh.reset_index()], ignore_index=True)
    summary.to_csv(OUT / "part_a_metrics.csv", index=False)
    gates = {}
    for period in ["A-VAL1", "A-VAL2"]:
        gates[period] = {
            "dd": bool(abs(val.loc[period, "max_dd"]) <= 0.70 * abs(bh.loc[period, "max_dd"])),
            "calmar": bool(val.loc[period, "calmar"] >= bh.loc[period, "calmar"]),
            "cagr": bool(val.loc[period, "cagr"] >= 0.70 * bh.loc[period, "cagr"]),
        }
    selected_pass = all(all(x.values()) for x in gates.values())
    payload = {
        "data_start": str(df.date.min().date()),
        "data_end": str(df.date.max().date()),
        "definitions": list(defs),
        "selected_definition": selected,
        "selected_pass": selected_pass,
        "filter_for_part_b": selected if selected_pass else "MA200",
        "gates": gates,
        "metrics": json.loads(summary.to_json(orient="records")),
    }
    (OUT / "part_a_summary.json").write_text(json.dumps(payload, indent=2), encoding="utf-8")
    if Image is not None:
        width, height, margin = 1400, 700, 50
        image = Image.new("RGB", (width, height), "white")
        draw = ImageDraw.Draw(image)
        draw.text((margin, 15), "R5 Part A: trend strategies vs IHSG buy-and-hold", fill="black")
        values = [float(v) for curve in curves.values() for v in curve.strategy_equity.tolist() + curve.buy_hold_equity.tolist()]
        lo, hi = min(values), max(values)
        span = max(hi - lo, 1e-9)
        colors = [(31, 119, 180), (214, 39, 40), (44, 160, 44), (148, 103, 189)]
        for idx, (key, curve) in enumerate(curves.items()):
            for col, field in [(colors[idx % len(colors)], "strategy_equity"), ((170, 170, 170), "buy_hold_equity")]:
                vals = curve[field].to_numpy(dtype=float)
                points = []
                for j, val in enumerate(vals):
                    x = margin + int((width - 2 * margin) * j / max(len(vals) - 1, 1))
                    y = height - margin - int((height - 2 * margin) * (val - lo) / span)
                    points.append((x, y))
                if len(points) > 1:
                    draw.line(points, fill=col, width=2)
            draw.text((margin + idx * 240, height - 30), key, fill=colors[idx % len(colors)])
        image.save(OUT / "part_a_equity.png")
    return payload


if __name__ == "__main__":
    print(json.dumps(run(), indent=2))
