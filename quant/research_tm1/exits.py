"""Mesin exit harian TM1. None = trade belum selesai sampai data beku (dikeluarkan, A1.6)."""
from __future__ import annotations

import numpy as np

ACT = 0.02
TRIGGER_LEBAR = 0.03  # S4: pullback melebar setelah puncak >= +3%


def hold_exit(closes: np.ndarray, e: int, n: int):
    x = e + n
    if x >= len(closes):
        return None
    return x, float(closes[x]), "time_target"


def trail_exit(op, hi, lo, cl, e: int, sl: float, pullback: float, max_hold: int | None, pullback_lebar: float | None = None):
    """Sama dengan research_r1.rules.simulate_exit (E-main / E-notime, sl_rule D-close)."""
    entry = float(cl[e])
    stop, act = entry * (1 - sl), entry * (1 + ACT)
    peak = entry
    for d in range(e + 1, len(cl)):
        o, h, low, c = float(op[d]), float(hi[d]), float(lo[d]), float(cl[d])
        if c <= stop:
            return d, c, "stop_loss"
        candidate = max(peak, h)
        if peak >= act:
            pb = pullback
            if pullback_lebar is not None and peak / entry - 1 >= TRIGGER_LEBAR:
                pb = pullback_lebar
            level = peak * (1 - pb)
            if low <= level:
                return d, min(o, level), "trailing_stop"
        peak = candidate
        if max_hold and d - e >= max_hold:
            return d, c, "time_target"
    return None
