<?php

return [
    'engine' => env('PREDICTION_ENGINE', 'baseline'),
    'python_endpoint' => env('PYTHON_PREDICTION_ENDPOINT'),
    'ranking_endpoint' => env(
        'PYTHON_RANKING_ENDPOINT',
        env('PYTHON_PREDICTION_ENDPOINT')
            ? preg_replace('/\/predict$/', '/rank-stocks', env('PYTHON_PREDICTION_ENDPOINT'))
            : null
    ),
    'timeout' => env('PYTHON_PREDICTION_TIMEOUT', 6),
    // Salinan harga untuk menghitung fitur saat melayani prediksi (diisi `prediction:refresh-serving-prices`).
    // Data latih tetap data/stocks/*.csv. Tes tidak boleh memakai salinan asli.
    'serving_data_dir' => env('PREDICTION_SERVING_DATA_DIR', env('APP_ENV') === 'testing'
        ? storage_path('framework/testing/serving_prices')
        : storage_path('app/serving_prices')),
    // Penanda pekerjaan mingguan (segarkan data latih, latih ulang); lihat WeeklyRunMarker.
    'marker_dir' => env('PREDICTION_MARKER_DIR', env('APP_ENV') === 'testing'
        ? storage_path('framework/testing/weekly_markers')
        : storage_path('app/weekly_markers')),
    // Batas umur (hari kalender) baris harga terakhir terhadap tanggal acuan; lebih tua = tidak diprediksi.
    'serving_max_stale_days' => (int) env('PREDICTION_SERVING_MAX_STALE_DAYS', 5),
    // Daftar 10 saham resmi yang dipakai melatih model V6A/V6B.
    'official_tickers' => ['BBCA', 'BBRI', 'BMRI', 'TLKM', 'ASII', 'GOTO', 'INDF', 'ICBP', 'ADRO', 'UNVR'],
    // Log append-only tebakan harian (PRED1 P0) dan scorecard evaluasinya.
    'log_path' => env('PREDICTION_LOG_PATH', env('APP_ENV') === 'testing'
        ? storage_path('framework/testing/prediction_log/log.jsonl')
        : storage_path('app/prediction_log/log.jsonl')),
    'scorecard_path' => env('PREDICTION_SCORECARD_PATH', env('APP_ENV') === 'testing'
        ? storage_path('framework/testing/prediction_log/scorecard.json')
        : base_path('output/prediction_log/scorecard.json')),
];
