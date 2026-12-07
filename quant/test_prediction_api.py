import sys
import unittest
from pathlib import Path
from unittest.mock import patch

import numpy as np

QUANT_DIR = Path(__file__).resolve().parent
if str(QUANT_DIR) not in sys.path:
    sys.path.insert(0, str(QUANT_DIR))

import prediction_api


class _StubModel:
    def __init__(self, classes, proba_row):
        self.classes_ = np.array(classes)
        self._proba = np.array([proba_row], dtype=float)

    def predict(self, frame):
        return np.array([self.classes_[int(np.argmax(self._proba[0]))]])

    def predict_proba(self, frame):
        return self._proba


class PredictionApiProbabilitiesTest(unittest.TestCase):
    def _make_store(self, classes, proba_row, model_version, trained_at, feature_columns):
        store = prediction_api.PredictionModelStore([])
        store.model = _StubModel(classes, proba_row)
        store.metadata = {
            "model_version": model_version,
            "trained_at": trained_at,
            "label_type": "directional_3class",
            "feature_columns": feature_columns,
            "selected_model": {"model_name": "stub_model"},
        }
        return store

    def test_predict_directional_returns_probabilities_and_trained_at(self):
        fake_store = self._make_store(
            classes=["down", "flat", "up"],
            proba_row=[0.2, 0.3, 0.5],
            model_version="v6a_stub",
            trained_at="2026-12-07T11:58:56+07:00",
            feature_columns=["return_5d", "atr14_pct"],
        )

        with (
            patch.dict(prediction_api.production_stores, {"technical": fake_store}, clear=False),
            patch.object(prediction_api, "reload_if_changed", return_value=None),
        ):
            result = prediction_api.predict(
                prediction_api.PredictionRequest(
                    features={"stock": "BBCA", "return_5d": 0.01, "atr14_pct": 0.02},
                    model_variant="technical",
                )
            )

        self.assertEqual(result["predicted_direction"], "up")
        self.assertEqual(result["probability"], 0.5)
        self.assertEqual(result["confidence"], 0.5)
        self.assertEqual(result["probabilities"], {"down": 0.2, "flat": 0.3, "up": 0.5})
        self.assertEqual(result["model_version"], "v6a_stub")
        self.assertEqual(result["trained_at"], "2026-12-07T11:58:56+07:00")

    def test_predict_dewa_regime_returns_probabilities_and_trained_at(self):
        fake_store = self._make_store(
            classes=["move", "no_move"],
            proba_row=[0.634567, 0.365433],
            model_version="dewa_regime_stub",
            trained_at="2026-07-21T17:36:23+07:00",
            feature_columns=["return_5d", "atr14_pct"],
        )

        with (
            patch.dict(prediction_api.production_stores, {"dewa_regime": fake_store}, clear=False),
            patch.object(prediction_api, "reload_if_changed", return_value=None),
        ):
            result = prediction_api.predict(
                prediction_api.PredictionRequest(
                    features={"stock": "DEWA", "return_5d": 0.02, "atr14_pct": 0.05},
                    model_variant="dewa_regime",
                )
            )

        self.assertEqual(result["predicted_regime"], "move")
        self.assertEqual(result["probability"], 0.6346)
        self.assertEqual(result["probabilities"], {"move": 0.634567, "no_move": 0.365433})
        self.assertEqual(result["model_version"], "dewa_regime_stub")
        self.assertEqual(result["trained_at"], "2026-07-21T17:36:23+07:00")

    def test_predict_technical_sentiment_insufficient_includes_metadata(self):
        fake_store = self._make_store(
            classes=["down", "flat", "up"],
            proba_row=[0.2, 0.3, 0.5],
            model_version="v6b_stub",
            trained_at="2026-12-07T11:59:06+07:00",
            feature_columns=["return_5d", "weighted_sentiment_5d"],
        )

        with (
            patch.dict(prediction_api.production_stores, {"technical_sentiment": fake_store}, clear=False),
            patch.object(prediction_api, "reload_if_changed", return_value=None),
        ):
            result = prediction_api.predict(
                prediction_api.PredictionRequest(
                    features={"stock": "BBCA", "return_5d": 0.01, "news_volume_5d": 0},
                    model_variant="technical_sentiment",
                )
            )

        self.assertIsNone(result["predicted_direction"])
        self.assertIsNone(result["probabilities"])
        self.assertFalse(result["has_sufficient_sentiment_data"])
        self.assertEqual(result["model_version"], "v6b_stub")
        self.assertEqual(result["trained_at"], "2026-12-07T11:59:06+07:00")


if __name__ == "__main__":
    unittest.main()
