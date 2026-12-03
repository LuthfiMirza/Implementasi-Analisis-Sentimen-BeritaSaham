<?php

// Uji maju B-S8 (docs/research/FORWARD_PATTERN_B_STOP_PROTOCOL.md): ringkasan yang ditulis
// quant/forward_basket/run_patterns_stop.py dan ditampilkan di /trades.
return [
    'latest_path' => base_path('output/forward_patterns_stop/latest.json'),
    'stop_pct' => 0.08,
    'hold_days' => 20,
    'target_pairs' => 40,
];
