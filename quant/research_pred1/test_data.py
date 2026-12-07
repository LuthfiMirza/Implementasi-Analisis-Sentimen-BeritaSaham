from __future__ import annotations

import json
from pathlib import Path
import sys
import tempfile
import unittest

import pandas as pd

HERE = Path(__file__).resolve().parent
if str(HERE.parent) not in sys.path:
    sys.path.insert(0, str(HERE.parent))

from research_pred1 import data as pred1_data


def _write_csv(path: Path, dates: list[str], adj_closes: list[float], raw_closes: list[float] | None = None) -> None:
    raw = raw_closes if raw_closes is not None else adj_closes
    df = pd.DataFrame(
        {
            "date": dates,
            "open": raw,
            "high": [p * 1.01 for p in raw],
            "low": [p * 0.99 for p in raw],
            "close": raw,
            "adj_close": adj_closes,
            "volume": [1_000_000] * len(dates),
            "dividends": [0.0] * len(dates),
            "splits": [0.0] * len(dates),
            "source": ["yfinance_raw_daily"] * len(dates),
        }
    )
    path.parent.mkdir(parents=True, exist_ok=True)
    df.to_csv(path, index=False)


class Pred1FrozenDataTest(unittest.TestCase):
    def test_normalize_tickers_and_before_exclusive(self) -> None:
        cleaned = pred1_data.normalize_tickers(["bbca", " BBCA ", "ihsg", "bad code", "BBRI", "2INVALID", "GOTO"])
        self.assertEqual(["BBCA", "BBRI", "GOTO"], cleaned)
        self.assertEqual("2026-12-08", pred1_data.compute_before_exclusive("2026-12-07"))

    def test_jump_detection_boundary_and_label_contamination_mask(self) -> None:
        dates = [f"2026-01-{day:02d}" for day in range(1, 16)]
        # Exact +35.0% at index 3 is NOT flagged (> 35% strict); +35.1% at index 8 IS flagged
        prices = [100.0] * 15
        prices[3] = 135.0
        for i in range(4, 8):
            prices[i] = 135.0
        prices[8] = 135.0 * 1.351
        for i in range(9, 15):
            prices[i] = prices[8]

        df = pd.DataFrame({"date": dates, "close": prices, "adj_close": prices})
        jumps = pred1_data.detect_jump_dates(df, threshold=0.35, price_col="adj_close")
        self.assertFalse(bool(jumps.iloc[3]))
        self.assertTrue(bool(jumps.iloc[8]))
        self.assertEqual(1, int(jumps.sum()))

        # Horizon 5: rows t where index 8 falls in (t, t+5] => t in {3, 4, 5, 6, 7}
        mask5 = pred1_data.label_jump_contaminated_mask(df, horizon=5, threshold=0.35, price_col="adj_close")
        expected_true = {3, 4, 5, 6, 7}
        actual_true = {i for i, flag in enumerate(mask5.tolist()) if flag}
        self.assertEqual(expected_true, actual_true)
        # Also verify negative drop (< -35%, e.g. -50% unadjusted split) is flagged
        df_neg = pd.DataFrame({"date": dates[:5], "close": [100.0, 100.0, 50.0, 50.0, 50.0], "adj_close": [100.0, 100.0, 50.0, 50.0, 50.0]})
        jumps_neg = pred1_data.detect_jump_dates(df_neg, threshold=0.35, price_col="adj_close")
        self.assertTrue(bool(jumps_neg.iloc[2]))
        self.assertEqual(1, int(jumps_neg.sum()))
        # Prices are never mutated
        self.assertAlmostEqual(135.0 * 1.351, float(df["adj_close"].iloc[8]))

    def test_build_frozen_dataset_manifest_checksums_and_freeze_guard(self) -> None:
        dates = ["2026-01-02", "2026-01-05", "2026-01-06", "2026-01-07", "2026-01-08", "2026-01-09"]

        def fake_runner(series, target_dir, period, before_exclusive):
            self.assertEqual("max", period)
            self.assertEqual("2026-01-10", before_exclusive)
            out = []
            for name, symbol in series:
                if name == "FAIL":
                    out.append(
                        {
                            "name": name,
                            "symbol": symbol,
                            "status": "invalid",
                            "rows": 0,
                            "date_start": None,
                            "date_end": None,
                            "issues": ["empty_history"],
                        }
                    )
                    continue
                prices = [100.0, 101.0, 102.0, 150.0, 151.0, 152.0] if name == "BBCA" else [100.0] * 6
                _write_csv(target_dir / f"{name}.csv", dates, prices)
                out.append(
                    {
                        "name": name,
                        "symbol": symbol,
                        "status": "rebuilt",
                        "rows": 6,
                        "date_start": dates[0],
                        "date_end": dates[-1],
                        "issues": [],
                    }
                )
            return out

        with tempfile.TemporaryDirectory() as tmpdir:
            cache_dir = Path(tmpdir) / "cache"
            audit_path = Path(tmpdir) / "audit" / "dataset_manifest.json"
            manifest = pred1_data.build_frozen_dataset(
                tickers=["BBCA", "BBRI", "FAIL"],
                freeze_date="2026-01-09",
                cache_dir=cache_dir,
                audit_summary_path=audit_path,
                chunk_size=2,
                max_workers=1,
                chunk_runner=fake_runner,
            )

            self.assertEqual(3, manifest["universe"]["requested_tickers"])
            self.assertEqual(2, manifest["universe"]["succeeded_tickers"])
            self.assertEqual(1, manifest["universe"]["failed_tickers"])
            self.assertEqual(1, manifest["daily_jump_audit"]["adj_close_jump_count"])
            self.assertEqual("excluded_from_labels_not_hand_repaired", manifest["daily_jump_audit"]["policy"])
            self.assertTrue(audit_path.is_file())

            ok, mismatches = pred1_data.verify_manifest_checksums(cache_dir)
            self.assertTrue(ok)
            self.assertEqual([], mismatches)

            # Refuses to overwrite frozen manifest without force=True
            with self.assertRaises(FileExistsError):
                pred1_data.build_frozen_dataset(
                    tickers=["BBCA"],
                    freeze_date="2026-01-09",
                    cache_dir=cache_dir,
                    chunk_runner=fake_runner,
                )

            # Loaders enforce freeze_date
            ihsg = pred1_data.load_ihsg(cache_dir)
            self.assertEqual(6, len(ihsg))
            all_frames = pred1_data.load_all_tickers(cache_dir)
            self.assertEqual({"BBCA", "BBRI"}, set(all_frames.keys()))

            # Detect tampering via verify_manifest_checksums
            bbca_csv = cache_dir / "stocks" / "BBCA.csv"
            bbca_csv.write_text(bbca_csv.read_text(encoding="utf-8") + "\n", encoding="utf-8")
            ok_after, mismatches_after = pred1_data.verify_manifest_checksums(cache_dir)
            self.assertFalse(ok_after)
            self.assertIn("checksum_mismatch:stocks/BBCA.csv", mismatches_after)


if __name__ == "__main__":
    unittest.main()
