<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>500 | KeySignal</title>
    {{-- Sengaja tanpa Vite, database, atau layout app: halaman ini harus tetap tampil saat ada gangguan. --}}
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #0d0f14; color: #e2e8f0; font-family: system-ui, sans-serif; }
        main { max-width: 28rem; padding: 2rem; text-align: center; }
        .code { font-size: 3rem; font-weight: 700; color: #34d399; margin: 0; }
        h1 { font-size: 1.25rem; margin: .5rem 0; }
        p { color: #94a3b8; line-height: 1.6; }
        a { display: inline-block; margin-top: 1rem; padding: .6rem 1.2rem; border-radius: .6rem; background: #34d399; color: #0d0f14; font-weight: 600; text-decoration: none; }
    </style>
</head>
<body>
    <main>
        <p class="code">500</p>
        <h1>Ada gangguan di server</h1>
        <p>Permintaanmu gagal diproses. Coba lagi sebentar; kalau berulang, cek log aplikasi.</p>
        <a href="/dashboard">Kembali ke Dashboard</a>
    </main>
</body>
</html>
