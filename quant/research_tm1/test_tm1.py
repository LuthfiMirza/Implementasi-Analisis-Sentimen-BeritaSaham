import sys
from pathlib import Path

import numpy as np
import pandas as pd
import pytest

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(HERE.parent / "research_r1"))

import engine as E  # noqa: E402
import signals as S  # noqa: E402
from exits import hold_exit, trail_exit  # noqa: E402
from rules import simulate_exit  # noqa: E402


def frame(close, volume=1e6, opens=None, highs=None, lows=None):
    c = np.array(close, dtype=float)
    o = c if opens is None else np.array(opens, dtype=float)
    return pd.DataFrame({
        "date": pd.bdate_range("2022-01-03", periods=len(c)).strftime("%Y-%m-%d"),
        "open": o, "high": c if highs is None else highs, "low": c if lows is None else lows,
        "close": c, "volume": np.full(len(c), volume, dtype=float),
    })


def random_walk(n=400, seed=1, vol=0.03):
    rng = np.random.default_rng(seed)
    c = 1000 * np.cumprod(1 + rng.normal(0, vol, n))
    o = np.r_[c[0], c[:-1]] * (1 + rng.normal(0, 0.01, n))
    h = np.maximum(o, c) * (1 + rng.random(n) * 0.02)
    lo = np.minimum(o, c) * (1 - rng.random(n) * 0.02)
    return frame(c, opens=o, highs=h, lows=lo, volume=1e9)


def test_rsi_dan_ma20():
    g = S.indicators(frame(range(100, 140)))
    assert g.rsi.iloc[-1] == pytest.approx(100.0)
    assert g.ma20.iloc[-1] == pytest.approx(np.mean(range(120, 140)))
    turun = S.indicators(frame(range(200, 160, -1)))
    assert turun.rsi.iloc[-1] == pytest.approx(0.0)


def test_likuiditas_hanya_pakai_hari_sebelumnya():
    df = frame([100] * 40)
    df.loc[30, "volume"] = 1e15
    g = S.indicators(df)
    assert g.liq.iloc[30] == pytest.approx(100 * 1e6)
    assert g.liq.iloc[31] > 1e12


def test_sinyal_positif_dan_negatif():
    flat = [100.0] * 30
    g = S.indicators(frame(flat + [94.0]))
    assert bool(S.s1(g).iloc[-1]) and not bool(S.s1(g).iloc[-2])
    assert not bool(S.s1(S.indicators(frame(flat + [96.0]))).iloc[-1])
    assert bool(S.s8(S.indicators(frame(flat + [101.0]))).iloc[-1])
    assert not bool(S.s8(S.indicators(frame(flat + [100.0]))).iloc[-1])
    assert bool(S.s3(S.indicators(frame(flat + [105.0]))).iloc[-1])
    assert not bool(S.s3(S.indicators(frame(flat + [105.0, 106.0]))).iloc[-1])  # cross pertama saja
    bounce = S.indicators(frame(flat + [95, 90, 85, 80, 76, 72, 70, 72]))
    assert bool(S.s12(bounce).iloc[-1]) and bool(S.s11(bounce).iloc[-2])
    assert bool(S.s10(S.indicators(frame(flat + [95.0, 103.0]))).iloc[-1])
    flag = [100.0] * 20 + list(np.linspace(100, 125, 11)) + [125, 124, 125, 126, 125]
    assert bool(S.s9(S.indicators(frame(flag))).iloc[-1])
    b = frame(flat + [106.0])
    b.loc[len(b) - 1, "volume"] = 2e6
    assert bool(S.s6(S.indicators(b)).iloc[-1])
    assert bool(S.s5(S.indicators(frame(flat + [70.0, 60.0, 55.0]))).iloc[-1])


def test_s9_indeks_sama_dengan_skill():
    g = S.indicators(random_walk(300, 7, 0.05))
    c = g.close.tolist()
    for t in range(30, len(g)):
        seg = c[: t + 1]
        want = (seg[-6] / seg[-16] - 1 > 0.10) and ((max(seg[-5:]) - min(seg[-5:])) / seg[-1] < 0.05)
        assert bool(S.s9(g).iloc[t]) == want
        want8 = seg[-1] > max(seg[-21:-1])
        assert bool(S.s8(g).iloc[t]) == want8


@pytest.mark.parametrize("seed", [1, 2, 3])
def test_trailing_identik_dengan_r1(seed):
    g = random_walk(300, seed)
    op, hi, lo, cl = (g[k].to_numpy() for k in ["open", "high", "low", "close"])
    for e in range(0, 295):
        for mode, hold in [("E-main", 10), ("E-notime", None)]:
            ref = simulate_exit(g, e, mode=mode, sl_rule="D-close", target_hold_days=10)
            mine = trail_exit(op, hi, lo, cl, e, 0.035, 0.02, hold)
            if ref.result == "end_of_data":
                assert mine is None
            else:
                assert mine[0] == ref.exit_idx and mine[2] == ref.result
                assert mine[1] == pytest.approx(ref.exit_price)


def test_trailing_tidak_aktif_sebelum_2pct_dan_s4_melebar():
    cl = np.array([100, 101.5, 99, 99, 99.0])
    assert trail_exit(cl, cl, cl, cl, 0, 0.035, 0.02, None) is None
    # puncak +4%: pullback 2% biasa kena di 101,92; S4 (2,5%) baru di 101,40
    hi = np.array([100, 104, 103, 103.0]); lo = np.array([100, 103, 101.6, 101.6]); cl = np.array([100, 103.5, 102, 102.0])
    assert trail_exit(cl, hi, lo, cl, 0, 0.03, 0.02, None)[2] == "trailing_stop"
    assert trail_exit(cl, hi, lo, cl, 0, 0.03, 0.02, None, 0.025) is None


def test_entry_t1_biaya_sekali_dan_satu_posisi():
    g = S.indicators(frame(range(100, 160)))
    mask = np.zeros(len(g), bool); mask[[30, 31, 32, 45]] = True
    tr, unfinished = E.ticker_trades("X", g, mask, ("hold", 10))
    assert [t["signal_idx"] for t in tr] == [30, 45]
    assert tr[0]["entry"] == g.close[31] and tr[0]["exit"] == g.close[41]
    assert tr[0]["net"] == pytest.approx(g.close[41] / g.close[31] - 1 - 0.008)
    cd, _ = E.ticker_trades("X", g, mask, ("hold", 10), cooldown=5)
    assert [t["signal_idx"] for t in cd] == [30, 45]
    mask[[36]] = True
    cd, _ = E.ticker_trades("X", g, mask, ("hold", 10), cooldown=5)
    assert [t["signal_idx"] for t in cd] == [30, 36, 45]  # cooldown boleh tumpang tindih


def test_belum_selesai_dikeluarkan():
    assert hold_exit(np.arange(10.0), 5, 10) is None
    g = S.indicators(frame(range(100, 140)))
    mask = np.zeros(len(g), bool); mask[35] = True
    tr, unfinished = E.ticker_trades("X", g, mask, ("hold", 10))
    assert tr == [] and unfinished == 1


def test_seed_sama_hasil_sama_dan_gerbang():
    frames = {"X": S.indicators(random_walk(400, 5))}
    tr, _ = E.strategy_trades("S8", frames)
    a = E.random_benchmark(tr, frames, ("hold", 10), True)
    b = E.random_benchmark(tr, frames, ("hold", 10), True)
    assert np.array_equal(a, b)
    m = E.metrics(tr, a, n_boot=200)
    assert set(E.gates(m)) == {"L1", "L2", "L3", "L4", "L5", "L6", "vonis"}
    assert E.gates({"n": 0})["vonis"] == "TIDAK LAYAK"


def test_entry_lag_nol_hanya_geser_hari_beli():
    g = S.indicators(frame(range(100, 160)))
    mask = np.zeros(len(g), bool); mask[30] = True
    tr, _ = E.ticker_trades("X", g, mask, ("hold", 10), entry_lag=0)
    assert tr[0]["entry"] == g.close[30] and tr[0]["exit"] == g.close[40]


def test_risiko_urutan_dd_dan_beruntun():
    import risk as K

    idx = np.array([[0, 1, 2, 3]])
    p = K.paths(idx, np.array([0.10, -0.10, -0.10, 0.20]), None)
    assert p["final"][0] == pytest.approx(18e6 * 1.1 * 0.81 * 1.2)
    assert p["max_dd"][0] == pytest.approx(0.81 - 1)
    assert p["streak"][0] == 2


def test_risiko_lot_acak_urutan_dan_seed():
    import risk as K

    net, entry = np.array([0.05, -0.03, 0.02, -0.04] * 5), np.full(20, 1000.0)
    one = K.paths(np.array([[0]]), net, entry)  # 25% x 18jt = 45 lot @1000
    assert one["final"][0] == pytest.approx(18e6 + 4500 * 1000 * 0.05)
    mahal = K.paths(np.array([[0]]), net, np.full(20, 1e6))
    assert mahal["final"][0] == 18e6  # lot tak terbeli
    a = K.trade_profile(net, entry, n_sim=300)
    assert a == K.trade_profile(net, entry, n_sim=300)
    v = a["A_semua_trade"]  # urutan saja: modal akhir hampir sama
    assert v["akhir_p95"] / v["akhir_p5"] - 1 < 0.01
    idx = K.order_matrix(20, 20, False, 50, np.random.default_rng(1))
    assert all(sorted(row) == list(range(20)) for row in idx.tolist())
    blk = K.block_matrix(10, 7, 3, 5, np.random.default_rng(1))
    assert blk.shape == (5, 7) and ((blk[:, 1] - blk[:, 0]) % 10 == 1).all()


def _path(*days):
    return np.array([list(days)], dtype=float)  # (1, hari, [o,h,l,c])


def test_tm_urutan_dalam_hari_dan_biaya():
    import timemachine as T

    r = T.run_plan(_path([1, 1.20, 0.90, 1]), 0.05, 0.10)  # dua level tersentuh -> stop dulu
    assert r["kind"][0] == "stop" and r["net"][0] == pytest.approx(-0.058)
    r = T.run_plan(_path([0.90, 1.20, 0.85, 1]), 0.05, 0.10)  # gap turun: keluar di open
    assert r["net"][0] == pytest.approx(-0.108)
    r = T.run_plan(_path([1.15, 1.20, 0.90, 1]), 0.05, 0.10)  # gap naik: keluar di open
    assert r["kind"][0] == "target" and r["net"][0] == pytest.approx(0.142)
    r = T.run_plan(_path([1, 1.02, 0.99, 1.01], [1, 1.01, 0.99, 1.01]), 0.05, 0.10)
    assert r["kind"][0] == "waktu" and r["held"][0] == 2 and r["net"][0] == pytest.approx(1.01 ** 2 - 1.008)


def test_tm_konstan_seed_dan_tanpa_lookahead():
    import timemachine as T

    c = 100 * 1.01 ** np.arange(200)
    s = T.simulate(frame(c), 0.05, 0.10, 5, 120, n_paths=200)
    assert s["simulasi"]["p_waktu"] == 1.0
    assert s["simulasi"]["rata_net"] == pytest.approx(1.01 ** 5 - 1.008)
    assert s["nyata"]["n"] == 120 - 5 + 1
    g = random_walk(400, 9)
    cut = g.date.iloc[299]
    a = T.simulate(g, 0.07, 0.10, 10, 250, asof=cut, n_paths=500)
    g2 = g.copy(); g2.loc[300:, ["open", "high", "low", "close"]] *= 5
    assert a == T.simulate(g2, 0.07, 0.10, 10, 250, asof=cut, n_paths=500)
    assert a["asof"] == cut


def test_tm_blok_berurutan_volume_nol_dan_data_kurang():
    import timemachine as T

    r = np.arange(40, dtype=float).reshape(10, 4)
    p = T.block_paths(r, 7, 50, np.random.default_rng(1))
    assert p.shape == (50, 7, 4) and (np.diff(p[:, :5, 0], axis=1) == 4).all()
    g = random_walk(100, 2)
    g.loc[50, "volume"] = 0
    assert len(T.ratios(g)[0]) == 98
    with pytest.raises(ValueError):
        T.simulate(random_walk(50), 0.05, 0.1, 5, 120)
    assert T.simulate(random_walk(100), 0.05, 0.1, 5, 120, n_paths=50)["data_kurang"]


def test_t6_kalibrasi_dan_gerbang():
    import t6_honesty as H

    pred = np.r_[np.full(100, 0.35), np.full(100, 0.62)]
    act = np.r_[np.ones(35), np.zeros(65), np.ones(62), np.zeros(38)]
    c = H.calibration(pred, act)
    assert c["selisih_rata"] == pytest.approx(0.0) and H.passes(c) and len(c["kelompok"]) == 2
    c = H.calibration(pred, np.zeros(200))
    assert c["selisih_rata"] == pytest.approx(0.485) and not H.passes(c)
    assert H.calibration([0.3] * 40, [0] * 40)["kelompok"][0]["kelompok"] == "30-40%"


def test_t6_hasil_nyata_dalam_periode_dan_saham_tanpa_lookahead():
    import t6_honesty as H

    g = frame(100 * 1.01 ** np.arange(30))
    assert H.outcome(g, 0, 0.05, 0.5, 5, g.date.iloc[5])["net"] == pytest.approx(1.01 ** 5 - 1.008)
    assert H.outcome(g, 0, 0.05, 0.5, 5, g.date.iloc[4]) is None
    assert H.outcome(g, 27, 0.05, 0.5, 5, "2099-01-01") is None
    frames = {f"S{i}": random_walk(300, i) for i in range(30)}
    cal = frames["S0"].date.tolist()
    a = H.pick_stocks(frames, cal)
    for df in frames.values():
        df.loc[251:, "volume"] = 1
    assert a == H.pick_stocks(frames, cal) and len(a[0]) == 20


def test_tm2_riwayat_dan_evaluasi_rencana():
    import plan_data as P

    g = frame(100 * 1.02 ** np.arange(80))
    r = P.info(g, 5, 0.05, 0.05)
    h = r["riwayat"][0]
    assert h["n"] == 75 and h["target"] == 75 and h["stop"] == 0 and h["rata_net_saat_stop"] is None
    assert "p_target" not in h and r["hari_data"] == 79
    plan = {"data_date": g.date.iloc[70], "close_prev": g.close.iloc[69], "entry": g.close.iloc[70],
            "stop": g.close.iloc[70] * 0.9, "target": g.close.iloc[70] * 1.05, "days": 5}
    e = P.evaluate_plan(g, plan)
    assert e["status"] == "target" and e["hari"] == 3 and e["tanggal"] == g.date.iloc[73]
    assert P.evaluate_plan(g, plan | {"data_date": g.date.iloc[79], "close_prev": g.close.iloc[78]})["status"] == "menunggu"
    flat = frame([100.0] * 40)
    p = {"data_date": flat.date.iloc[37], "close_prev": 100, "entry": 100, "stop": 90, "target": 120, "days": 5}
    assert P.evaluate_plan(flat, p) == {"status": "berjalan", "hari": 2, "net": pytest.approx(-0.008)}
    split = flat.assign(open=50.0, high=50.0, low=50.0, close=50.0)  # koreksi split sesudah dicatat
    assert P.evaluate_plan(split, p)["net"] == pytest.approx(-0.008)
