<!DOCTYPE html>
<html lang="id" class="[color-scheme:dark]">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ $heading }} | KeySignal</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-[var(--bg-base)] font-sans text-slate-100 antialiased">
        <main class="mx-auto grid min-h-screen max-w-5xl content-center gap-6 px-5 py-10 lg:grid-cols-2 lg:items-center lg:gap-20">
            <div class="mx-auto w-full max-w-md">
                <a href="/" class="inline-flex items-center gap-3 text-2xl font-bold tracking-tight">
                    <x-application-logo class="h-10 w-10 text-emerald-400" /> KeySignal
                </a>
                <div class="mt-8 hidden lg:block">
                    <p class="text-4xl font-semibold tracking-tight">Riset dan jurnal trading saham IDX</p>
                    <ul class="mt-8 space-y-3 border-l-2 border-emerald-400 pl-5 text-slate-300">
                        <li>Jurnal &amp; rencana trade</li>
                        <li>Berita &amp; sentimen</li>
                        <li>Uji maju tanpa uang</li>
                    </ul>
                </div>
            </div>
            <section class="guest-card mx-auto w-full max-w-md rounded-2xl border border-slate-700 bg-[var(--bg-panel)] p-6 sm:p-8">
                <h1 class="mb-6 text-2xl font-semibold">{{ $heading }}</h1>
                {{ $slot }}
            </section>
        </main>
    </body>
</html>
