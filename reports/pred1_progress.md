# PRED1 Progress Tracker

Baseline status saved in `laravel-app/reports/pred1_baseline_status.txt`.

| Task | Scope | Status | Report | Notes |
|---|---|---|---|---|
| T1 | P0: daily prediction logger & scorer | done (audited: PASS) | `reports/pred1_T1.md` | Protocol locked, logger+scorer+API probabilities+schedule done |
| T2 | P1a + P1b: cross-section rank & backtest null fix | done (audited: PASS) | `reports/pred1_T2.md` | Serving rank aligned (5/130 V6A changed); BUMI/DEWA backtest null fix verified |
| T3 | P1c + P1d: stale claims, BUY/SELL badge, confidence hiding | done (audit fixes applied) | `reports/pred1_T3.md` | Fixed both audit findings (Dashboard hides badge when no insights; DSS narrative uses `PredictionDisplay::statusLabel` without confidence); 770/770 PHPUnit, Pint & Vite build green |
| T4 | Frozen OHLCV research dataset | done (audited: PASS) | `reports/pred1_T4.md` | Frozen 2026-12-07: 918/965 stocks + IHSG, SHA-256 verified (919 files) |
| T5 | P1e non-official accuracy & P1f DEWA eval | done (audited: PASS) | `reports/pred1_T5.md` | P1e PASSED (+4.62 pp, 6/8; 2 latest folds negative); P1f DEWA GB walk-forward added |
| T6 | P2 volatility warning study & conditional UI | done (audited: PASS; feature FAILED) | `reports/pred1_T6.md` | Candidate A selected; FAILED locked 4/4 gate (2025 1.48x, 2026 1.41x < 1.5x); `/rencana-trade` untouched |
| T7 | P3a relative ranking engine & leakage tests | done (audited: PASS) | `reports/pred1_T7.md` | Engine + 8 unit tests + all 3 leakage tests PASSED on dev (2016–2022) |
| T8 | P3b one-shot final test (2023–2026) | done (FAILED locked gates) | `reports/pred1_T8.md` | Run ONCE untouched: 3/6 gates passed (G2/G4/G5), 3/6 FAILED (G1 CI95 low -0.35%, G3 2/4 yrs vs momentum, G6 daily DD -37.77% > 35%); total +75.87% vs EW -9.40% |
