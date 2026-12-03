"""12 strategi TM1 (§4 + amandemen A1.2, A1.4, A1.5). Fungsi murni: DataFrame satu saham -> boolean."""
from __future__ import annotations

import numpy as np
import pandas as pd

WARMUP = 60
LIQ_MIN = 30e9


def rsi14(close: pd.Series) -> pd.Series:
    d = close.diff()
    gain = d.clip(lower=0).ewm(alpha=1 / 14, adjust=False).mean()
    loss = (-d.clip(upper=0)).ewm(alpha=1 / 14, adjust=False).mean()
    return 100 - 100 / (1 + gain / loss)


def indicators(g: pd.DataFrame) -> pd.DataFrame:
    g = g.reset_index(drop=True).copy()
    o, h, lo, c, v = (g[k].astype(float) for k in ["open", "high", "low", "close", "volume"])
    g["rsi"] = rsi14(c)
    g["ret1"] = c / c.shift(1) - 1
    g["ret2"] = c / c.shift(2) - 1
    g["dd20"] = c / c.rolling(20).max() - 1
    g["ma20"] = c.rolling(20).mean()
    g["volx"] = v / v.shift(1).rolling(20).mean()
    g["liq"] = (c * v).shift(1).rolling(20).mean()  # hari t-20..t-1
    low14, high14 = lo.rolling(14).min(), h.rolling(14).max()
    g["stoch"] = 100 * (c - low14) / (high14 - low14).replace(0, np.nan)
    sd = c.rolling(20).std()
    g["pctb"] = (c - (g["ma20"] - 2 * sd)) / (4 * sd).replace(0, np.nan)
    return g


def s1(g, use_drawdown: bool = True):
    hit = g.ret2 <= -0.05
    return hit | (g.dd20 <= -0.20) if use_drawdown else hit


def s2(g):
    return g.rsi > 60


def s3(g):
    th = g.close.rolling(10).min().shift(1) * 1.05
    return (g.close.shift(1) < th) & (g.close >= th)


def s4(g):
    dip = (g.stoch < 30) | (g.pctb < 0.25) | (g.rsi < 45)
    return dip & (g.close > g.open) & (g.close > g.close.shift(1))


def s5(g):
    return (g.rsi <= 31) & (g.close <= g.ma20 * 0.86)


def s6(g):
    return (g.ret1 >= 0.05) & (g.volx >= 1.1) & (g.close >= g.ma20)


def s8(g):
    return g.close > g.close.shift(1).rolling(20).max()


def s9(g):
    c = g.close
    run = c.shift(5) / c.shift(15) - 1
    rng5 = (c.rolling(5).max() - c.rolling(5).min()) / c
    return (run > 0.10) & (rng5 < 0.05)


def s10(g):
    c = g.close
    return (c.shift(1) < c.shift(1).rolling(20).mean()) & (c > g.ma20)


def s11(g):
    return g.rsi < 30


def s12(g):
    return (g.rsi.shift(1) < 30) & (g.close > g.close.shift(1))


# exit: ("hold", n) atau ("trail", sl, pullback, maks_hari | None, pullback_setelah_3pct | None)
GAB = ("trail", 0.035, 0.02, 10, None)
STRATEGIES = {
    "S1": dict(name="GABUNGAN", fn=s1, exit=GAB, asal=["BUMI", "DEWA", "BRPT", "SMGR", "ESSA", "UNVR", "PTRO", "ENRG", "RAJA", "INET", "PSAB"]),
    "S2": dict(name="MOMENTUM", fn=s2, exit=GAB, asal=["BUMI", "DEWA", "BRPT", "DSSA"]),
    "S3": dict(name="BOTTOM_REBOUND", fn=s3, exit=("trail", 0.035, 0.02, None, None), asal=["BUMI", "DEWA"]),
    "S4": dict(name="TINS_BTT", fn=s4, exit=("trail", 0.03, 0.02, None, 0.025), asal=["TINS"]),
    "S5": dict(name="POLA_A", fn=s5, exit=("hold", 20), cooldown=5),
    "S6": dict(name="POLA_B", fn=s6, exit=("hold", 20), cooldown=5),
    "S8": dict(name="BREAKOUT_20D", fn=s8, exit=("hold", 10)),
    "S9": dict(name="BULL_FLAG", fn=s9, exit=("hold", 10)),
    "S10": dict(name="RECLAIM_MA20", fn=s10, exit=("hold", 10)),
    "S11": dict(name="OVERSOLD", fn=s11, exit=("hold", 10)),
    "S12": dict(name="OVERSOLD_BOUNCE", fn=s12, exit=("hold", 10)),
}
NO_DRAWDOWN_ASAL = {"SMGR", "INET"}  # S1 universe asal (A1.2)
