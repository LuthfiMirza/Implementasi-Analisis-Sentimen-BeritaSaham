<?php

return [
    'python_binary' => env('PYTHON_BINARY', 'python3'),
    'script' => base_path('quant/research_tm1/plan_data.py'),
    'timeout' => 60,
    'log_path' => storage_path('app/rencana_trade/log.jsonl'),

    // Hasil riset TM1 (read-only) untuk profil strategi asal.
    'summary_path' => base_path('output/research_tm1/summary.json'),
    'risk_path' => base_path('output/research_tm1/t4_risk.json'),
];
