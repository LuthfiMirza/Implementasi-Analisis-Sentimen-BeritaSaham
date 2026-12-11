<?php

// Papan Uji Maju (/uji-maju, UI1 R1). Hanya membaca hasil uji tanpa uang.
// log.jsonl = sumber evaluasi; latest.json = keadaan terakhir.
return [
    'log_dir' => storage_path('app'),
    'output_dir' => base_path('output'),
    'stale_after_days' => 4,
];
