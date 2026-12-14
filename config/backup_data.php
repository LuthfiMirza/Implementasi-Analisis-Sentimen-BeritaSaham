<?php

// Cadangan data lokal (perintah backup:data): database dan storage/app. Lihat docs/CADANGAN_DATA.md.
return [
    'dir' => env('BACKUP_DIR', (getenv('HOME') ?: '/Users/mac').'/Backups/KeySignal'),
    'keep' => (int) env('BACKUP_KEEP', 14),
    'mysqldump' => env('MYSQLDUMP_BINARY', '/Applications/XAMPP/xamppfiles/bin/mysqldump'),
    'storage_path' => storage_path('app'),
    // Model sentimen (~18 GB) dan salinan lama data latih tidak dicadangkan harian.
    'exclude' => ['sentiment_model', 'backup_data_latih_*'],
];
