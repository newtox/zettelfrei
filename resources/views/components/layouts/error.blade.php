@props(['code', 'title', 'text'])
@php
    // Error pages may render while the database is down, then the default theme has to do.
    $theme = rescue(fn () => \App\Models\Setting::siteTheme(), config('zettelfrei.default_theme'), report: false);
@endphp
<!DOCTYPE html>
<html lang="de" data-theme="{{ $theme }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="theme-color" content="#12241c">
    <title>{{ $code }} – {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <script>try{var t=localStorage.getItem('zf-theme');if(t)document.documentElement.dataset.theme=t}catch(e){}</script>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-dvh antialiased">
    <main class="mx-auto flex min-h-dvh max-w-xl flex-col items-center justify-center px-5 py-12 text-center">
        <a href="{{ route('home') }}" class="mb-8 flex items-center gap-2.5 font-display text-lg">
            <svg viewBox="0 0 24 24" class="h-7 w-7" aria-hidden="true"><path d="M5 3h10l4 4v14H5z" fill="currentColor" class="text-glow"/><path d="M15 3v4h4" fill="none" stroke="currentColor" stroke-width="1.5" class="text-glow-ink" opacity=".35"/><path d="M8.5 13.2l2.4 2.4 4.6-5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" class="text-glow-ink"/></svg>
            {{ config('app.name') }}
        </a>
        <p class="font-display text-7xl text-glow tabular-nums">{{ $code }}</p>
        <h1 class="mt-4 text-2xl font-semibold">{{ $title }}</h1>
        <p class="mt-2 max-w-md text-muted">{{ $text }}</p>
        <div class="mt-8 flex flex-wrap justify-center gap-2">
            <a href="{{ route('home') }}" class="btn btn-primary">Zur Startseite</a>
            <button type="button" onclick="history.length > 1 ? history.back() : location.assign('{{ route('home') }}')" class="btn btn-quiet">Zurück</button>
        </div>
    </main>
</body>
</html>
