import sys
from pathlib import Path

import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))
import run_patterns_stop as B  # noqa: E402


def prices(closes):
    return pd.DataFrame({"date": pd.bdate_range("2026-12-07", periods=len(closes)), "close": closes})


def base(g, status="open", net=None):
    return {"ticker": "AAAA", "signal_date": "2026-12-04", "signal_close": 100.0, "rsi": 60.0, "ret_pct": 6.0,
            "vol_x": 2.0, "ihsg_trend_on": False, "entry_date": str(g["date"].iat[0].date()),
            "entry_price": float(g["close"].iat[0]), "status": status, "net_pct": net}


def test_stop_dicek_pada_close_dan_dijual_di_close_itu():
    g = prices([100, 93, 88, 130])
    t = B.apply_stop(base(g), g)
    assert (t["status"], t["exit_reason"], t["exit_price"]) == ("closed", "stop", 88.0)
    assert t["net_pct"] == -12.8


def test_hari_beli_tidak_kena_stop_dan_tepat_8_persen_kena():
    g = prices([100, 92])
    assert B.apply_stop(base(g), g)["exit_reason"] == "stop"
    one = prices([100])
    assert B.apply_stop(base(one), one)["status"] == "open"


def test_keluar_di_hari_ke_20():
    g = prices([100] * 20 + [110, 50])
    t = B.apply_stop(base(g), g)
    assert (t["exit_reason"], t["exit_price"], t["net_pct"]) == ("time", 110.0, 9.2)
    assert t["exit_date"] == str(g["date"].iat[20].date())


def test_belum_ada_entry_tetap_sinyal():
    g = prices([100])
    t = B.apply_stop({**base(g, status="signal"), "entry_date": None, "entry_price": None}, g)
    assert t["status"] == "signal" and t["net_pct"] is None


def test_ringkasan_hanya_pasangan_selesai():
    trades = [
        {"status": "closed", "base_status": "open", "net_pct": -9.0, "base_net_pct": None},
        {"status": "closed", "base_status": "closed", "net_pct": -9.0, "base_net_pct": 3.0},
        {"status": "closed", "base_status": "closed", "net_pct": 5.0, "base_net_pct": 5.0},
    ]
    s = B.summarize(trades)
    assert (s["pairs"], s["avg_stop_pct"], s["avg_no_stop_pct"]) == (2, -2.0, 4.0)


def test_sinyal_sebelum_4_des_tidak_dihitung(monkeypatch):
    g = prices([100, 101])
    old = {**base(g), "pattern": "B", "signal_date": "2026-12-03"}
    new = {**base(g), "pattern": "B"}
    pola_a = {**base(g), "pattern": "A"}
    monkeypatch.setattr(B, "build_trades", lambda *a: [old, new, pola_a])
    out = B.build_stop_trades(g.assign(ticker="AAAA"), pd.Series(dtype=bool), g["date"].max())
    assert [t["signal_date"] for t in out] == ["2026-12-04"]


def test_log_hanya_bertambah_saat_status_berubah(tmp_path):
    log = tmp_path / "log.jsonl"
    t = {"ticker": "AAAA", "signal_date": "2026-12-04", "status": "open", "base_status": "open"}
    assert B.append_log([t], "2026-12-08", "x", log) == 1
    assert B.append_log([t], "2026-12-09", "y", log) == 0
    assert B.append_log([{**t, "status": "closed"}], "2026-12-10", "z", log) == 1
    assert len(log.read_text().splitlines()) == 2
