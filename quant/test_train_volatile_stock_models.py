from __future__ import annotations

import json
from pathlib import Path
import sys
import tempfile
import unittest

import numpy as np
import pandas as pd

QUANT_DIR = Path(__file__).resolve().parent
if str(QUANT_DIR) not in sys.path:
    sys.path.insert(0, str(QUANT_DIR))

from run_special_volatile_stock_research import FEATURE_COLUMNS
import train_volatile_stock_models as tv


def _synthetic_dewa_dataset(n_rows: int = 900) -> pd.DataFrame:
    rng = np.random.default_rng(42)
    dates = pd.bdate_range("2021-01-04", periods=n_rows)
    data: dict[str, object] = {
        "ticker": ["DEWA"] * n_rows,
        "reference_date": dates.strftime("%Y-%m-%d"),
    }
    for col in FEATURE_COLUMNS:
        if col == "return_5d_cross_section_rank":
            data[col] = np.full(n_rows, 0.5)
        elif col in ("volume_spike_flag", "market_regime_bullish"):
            data[col] = rng.integers(0, 2, size=n_rows).astype(float)
        elif col == "regime_duration":
            data[col] = rng.integers(1, 50, size=n_rows).astype(float)
        else:
            data[col] = rng.normal(0.0, 0.05, size=n_rows)
    data["label_dewa_atr0_5_h5d"] = rng.choice(["down", "flat", "up"], size=n_rows, p=[0.3, 0.4, 0.3])
    return pd.DataFrame(data)


class TrainVolatileStockModelsDewaEvalTest(unittest.TestCase):
    def test_dewa_technical_produces_fresh_gradient_boosting_walk_forward_score(self) -> None:
        df = _synthetic_dewa_dataset(900)
        with tempfile.TemporaryDirectory() as tmpdir:
            tmp = Path(tmpdir)
            csv_path = tmp / "dataset_dewa_special.csv"
            out_dir = tmp / "candidate"
            df.to_csv(csv_path, index=False)

            result = tv.train_variant("dewa_technical", out_dir, dataset_override=csv_path)
            meta = json.loads(Path(result["metadata_path"]).read_text(encoding="utf-8"))

        self.assertEqual("gradient_boosting", meta["selected_model"]["model_name"])
        ref = meta["research_metrics_reference"]
        self.assertIsInstance(ref, dict)
        self.assertEqual(5, ref["purge_days"])
        self.assertGreaterEqual(ref["fold_count"], 1)

        by_name = {m["model_name"]: m for m in ref["models"]}
        self.assertIn("gradient_boosting", by_name)
        self.assertIn("random_baseline", by_name)
        self.assertIn("majority_class", by_name)

        gb_mean = by_name["gradient_boosting"]["mean_metrics"]
        rb_mean = by_name["random_baseline"]["mean_metrics"]
        self.assertIsInstance(gb_mean["f1_macro"], float)
        self.assertIsInstance(gb_mean["directional_accuracy"], float)
        self.assertIsInstance(rb_mean["f1_macro"], float)
        self.assertGreaterEqual(gb_mean["f1_macro"], 0.0)
        self.assertLessEqual(gb_mean["f1_macro"], 1.0)
        self.assertNotIn("fold_id", gb_mean)
        self.assertNotIn("train_rows", gb_mean)

    def test_evaluate_walk_forward_handles_missing_class_in_early_train_fold(self) -> None:
        df = _synthetic_dewa_dataset(450)
        # Early training rows have only 'flat' and 'down'; 'up' appears only later
        df.loc[df.index < 300, "label_dewa_atr0_5_h5d"] = np.where(df.index[:300] % 2 == 0, "flat", "down")
        res = tv.evaluate_walk_forward(
            df,
            list(FEATURE_COLUMNS),
            "label_dewa_atr0_5_h5d",
            "gradient_boosting",
            min_train_days=252,
            test_window_days=60,
            purge_days=5,
            max_folds=4,
        )
        self.assertGreaterEqual(res["fold_count"], 1)
        by_name = {m["model_name"]: m for m in res["models"]}
        self.assertIn("gradient_boosting", by_name)
        self.assertIn("random_baseline", by_name)


if __name__ == "__main__":
    unittest.main()
