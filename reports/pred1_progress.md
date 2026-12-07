# PRED1 Progress Tracker

Baseline status saved in `laravel-app/reports/pred1_baseline_status.txt`.

| Task | Scope | Status | Report | Notes |
|---|---|---|---|---|
| T1 | P0: daily prediction logger & scorer | done | `reports/pred1_T1.md` | Protocol locked, logger+scorer+API probabilities+schedule done; 267 live rows logged |
| T2 | P1a + P1b: cross-section rank & backtest null fix | done | `reports/pred1_T2.md` | Serving rank aligned (5/130 V6A predictions changed); BUMI/DEWA backtest null fix verified |
| T3 | P1c + P1d: stale claims, BUY/SELL badge, confidence hiding | done | `reports/pred1_T3.md` | Stale claims replaced by retrain_history, BUY/SELL -> Model: naik/turun/datar, confidence % hidden, Vite rebuilt |
| T4 | Frozen OHLCV research dataset | done | `reports/pred1_T4.md` | Frozen 2026-12-07: 918/965 stocks + IHSG, SHA-256 verified (919 files), 1,169 >35% jumps audited |
| T5 | P1e non-official accuracy & P1f DEWA eval | done | `reports/pred1_T5.md` | P1e PASSED (+4.62 pp, 6/8 active non-official; caveats noted); P1f DEWA GB walk-forward added (f1_macro 0.3673, gate untouched) |
| T6 | P2 volatility warning study & conditional UI | done | `reports/pred1_T6.md` | Candidate A selected (B beat A 0/4 yrs); FAILED locked 4/4 gate (2025 1.48x, 2026 1.41x < 1.5x); `/rencana-trade` untouched |
| T7 | P3a relative ranking engine & leakage tests (no final test) | done | `reports/pred1_T7.md` | Engine + 8 unit tests + all 3 leakage tests PASSED on dev (2016–2022 only); 2023–2026 locked |
| T8 | P3b final test run | NOT IN SCOPE | — | Explicitly excluded; waiting for audit PRED1 T1–T7 |
