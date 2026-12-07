<?php

// Berkas yang dibaca panel status pencatat (RecorderStatusService). Dipisah agar tes memakai berkas sementara.
return [
    'paths' => [
        'basket_log' => storage_path('app/forward_basket/log.jsonl'),
        'patterns_latest' => base_path('output/forward_patterns/latest.json'),
        'patterns_stop_latest' => base_path('output/forward_patterns_stop/latest.json'),
    ],
];
