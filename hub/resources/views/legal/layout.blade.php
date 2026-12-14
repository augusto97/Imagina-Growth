{{-- Páginas legales de la plataforma (0.42.0): una sola columna para leer, claro y oscuro, sin JavaScript ni cookies. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ $brand }}</title>
    <link rel="icon" href="/favicon.ico">
    <style>
        :root { color-scheme: light dark; --fg: #111827; --muted: #6b7280; --bg: #f9fafb; --card: #ffffff; --line: #e5e7eb; --accent: #2563eb; --ok: #047857; --warn: #b45309; }
        @media (prefers-color-scheme: dark) { :root { --fg: #f3f4f6; --muted: #9ca3af; --bg: #0b0f17; --card: #111827; --line: #1f2937; --accent: #60a5fa; --ok: #34d399; --warn: #fbbf24; } }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.65 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: var(--bg); color: var(--fg); }
        header.top { max-width: 760px; margin: 32px auto 0; padding: 0 16px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; justify-content: space-between; }
        header.top .name { font-weight: 600; font-size: 15px; display: flex; align-items: center; gap: 10px; }
        header.top img { height: 28px; width: auto; }
        header.top img.dark { display: none; }
        @media (prefers-color-scheme: dark) { header.top img.light.has-dark { display: none; } header.top img.dark { display: inline; } }
        nav.legal { display: flex; gap: 14px; flex-wrap: wrap; font-size: 13px; }
        nav.legal a { color: var(--muted); text-decoration: none; }
        nav.legal a[aria-current="page"] { color: var(--fg); font-weight: 600; }
        main { max-width: 760px; margin: 16px auto 48px; padding: 0 16px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 32px; }
        h1 { font-size: 24px; margin: 0 0 6px; line-height: 1.25; }
        h2 { font-size: 17px; margin: 28px 0 8px; line-height: 1.35; }
        p, ul, ol { margin: 0 0 12px; }
        ul, ol { padding-left: 20px; }
        li { margin: 4px 0; }
        .muted { color: var(--muted); font-size: 13px; }
        .ok { color: var(--ok); font-weight: 600; }
        .warn { color: var(--warn); font-weight: 600; }
        .box { border: 1px solid var(--line); border-radius: 10px; padding: 16px; margin: 16px 0; }
        a { color: var(--accent); }
        a:focus-visible, button:focus-visible, input:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        form.row { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
        input[type=text] { font: inherit; padding: 8px 10px; border-radius: 8px; border: 1px solid var(--line); background: var(--card); color: var(--fg); min-width: 220px; letter-spacing: .04em; }
        button { border: 0; border-radius: 8px; padding: 8px 14px; font: inherit; font-weight: 600; cursor: pointer; background: var(--accent); color: #fff; }
        footer { max-width: 760px; margin: 0 auto 32px; padding: 0 16px; }
        @media (max-width: 560px) { .card { padding: 20px; } h1 { font-size: 21px; } }
    </style>
</head>
<body>
<header class="top">
    <span class="name">
        @if ($logo)
            <img class="light{{ $logoDark ? ' has-dark' : '' }}" src="{{ $logo }}" alt="{{ $brand }}">
            @if ($logoDark)<img class="dark" src="{{ $logoDark }}" alt="{{ $brand }}">@endif
        @else
            {{ $brand }}
        @endif
    </span>
    <nav class="legal" aria-label="{{ __('Páginas legales') }}">
        <a href="{{ $pages['privacy'] }}" @if (($page ?? '') === 'privacy') aria-current="page" @endif>{{ __('Privacidad') }}</a>
        <a href="{{ $pages['terms'] }}" @if (($page ?? '') === 'terms') aria-current="page" @endif>{{ __('Términos') }}</a>
        <a href="{{ $pages['deletion'] }}" @if (($page ?? '') === 'deletion') aria-current="page" @endif>{{ __('Borrado de datos') }}</a>
    </nav>
</header>
<main>
    <article class="card">
        @yield('content')
    </article>
</main>
<footer>
    <p class="muted">
        {{ $company['name'] }}@if ($company['address']) · {{ $company['address'] }}@endif
        @if ($company['email']) · <a href="mailto:{{ $company['email'] }}">{{ $company['email'] }}</a>@endif
    </p>
</footer>
</body>
</html>
