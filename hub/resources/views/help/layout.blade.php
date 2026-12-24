<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    @unless ($indexable)
        <meta name="robots" content="noindex">
    @endunless
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#151a23" media="(prefers-color-scheme: dark)">
    <title>@yield('title')</title>
    @hasSection('summary')
        <meta name="description" content="@yield('summary')">
        <meta property="og:description" content="@yield('summary')">
    @endif
    {{-- Cómo se ve el enlace al mandarlo por WhatsApp. --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $business }}">
    <meta property="og:title" content="@yield('title')">
    @if ($logo)
        <meta property="og:image" content="{{ $logo }}">
    @endif
    @if ($canonical)
        <link rel="canonical" href="{{ $canonical }}">
    @endif
    {{-- La página de ayuda (0.91.0): CSS propio y pequeño, sin JavaScript, sin fuentes ni nada de afuera. De día y de noche (`HelpTheme`). --}}
    <style nonce="{{ $nonce }}">
        :root { color-scheme: light dark; --fg: #0f172a; --muted: #566273; --bg: #f7f8fa; --card: #fff; --tint: #f1f3f6; --line: #e4e8ee; --line-strong: #cbd3dd;
            --accent: {{ $theme['accent'] }}; --accent-fg: {{ $theme['accentFg'] }}; --ink: {{ $theme['ink'] }}; --wash: color-mix(in srgb, var(--accent) 9%, #fff);
            --ok: #047857; --wa: #0d7a33; --shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 14px 34px -22px rgba(15, 23, 42, .28); }
        @media (prefers-color-scheme: dark) {
            :root { --fg: #eef1f6; --muted: #a5b0c0; --bg: #0f131a; --card: #151a23; --tint: #1b212c; --line: #28303d; --line-strong: #3b4657;
                --accent: {{ $theme['nightAccent'] }}; --accent-fg: {{ $theme['nightAccentFg'] }}; --ink: {{ $theme['nightInk'] }}; --wash: color-mix(in srgb, var(--accent) 14%, #0f131a);
                --ok: #6ee7b7; --shadow: none; }
        }
        * { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; scroll-padding-top: 16px; }
        body { margin: 0; min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; font: 16px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background: var(--bg); color: var(--fg); }
        h1, h2, h3, p, ul { margin: 0; }
        h1, h2, h3 { letter-spacing: -.012em; line-height: 1.25; text-wrap: balance; }
        a { color: var(--ink); text-underline-offset: 3px; }
        :focus-visible { outline: 3px solid var(--ink); outline-offset: 2px; border-radius: 6px; }
        main:focus, .useful:focus { outline: 0; }
        svg.i { width: 18px; height: 18px; flex: none; }
        .sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .skip { position: absolute; left: 12px; top: -60px; z-index: 3; padding: 10px 14px; background: var(--card); border-radius: 8px; }
        .skip:focus { top: 12px; }
        .wrap { width: 100%; max-width: 920px; margin: 0 auto; padding: 0 16px; }
        .muted { color: var(--muted); }
        .pv { display: flex; align-items: center; justify-content: center; gap: 8px; padding: 8px 14px; background: #0f172a; color: #fff; font-size: 13.5px; font-weight: 600; text-align: center; }

        header.top { background: var(--card); border-bottom: 1px solid var(--line); }
        header.top .wrap { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 60px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; min-width: 0; min-height: 44px; color: inherit; text-decoration: none; font-weight: 650; }
        .brand img { display: block; max-height: 34px; max-width: 170px; object-fit: contain; }
        .brand span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .logo { background: #fff; border-radius: 6px; padding: 3px; }
        .away { display: inline-flex; align-items: center; gap: 6px; min-height: 44px; font-size: 14.5px; white-space: nowrap; text-decoration: none; }

        .hero { background: var(--wash); border-bottom: 1px solid var(--line); padding: 34px 0 36px; }
        .hero h1 { font-size: 27px; }
        .hero p { margin-top: 6px; color: var(--muted); max-width: 60ch; }
        .hero.small { padding: 16px 0 18px; }
        @media (min-width: 720px) { .hero { padding: 54px 0 56px; text-align: center; } .hero h1 { font-size: 34px; } .hero p { margin: 8px auto 0; font-size: 17px; } .hero.small { padding: 20px 0 22px; } }
        .search { display: flex; gap: 8px; margin-top: 18px; }
        .hero.small .search { margin: 0; }
        @media (min-width: 720px) { .hero .search { max-width: 640px; margin-left: auto; margin-right: auto; } .hero.thin .search { max-width: 720px; margin: 0 auto; } }
        .search .box { position: relative; flex: 1; min-width: 0; }
        .search svg.i { position: absolute; left: 14px; top: 50%; margin-top: -9px; color: var(--muted); pointer-events: none; }
        input[type=search], textarea { width: 100%; font: inherit; font-size: 16px; color: var(--fg); background: var(--card); border: 1px solid var(--line-strong); border-radius: 12px; }
        input[type=search] { min-height: 50px; padding: 10px 12px 10px 42px; -webkit-appearance: none; appearance: none; }
        textarea { min-height: 84px; padding: 10px 12px; resize: vertical; }
        input::placeholder, textarea::placeholder { color: var(--muted); opacity: 1; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 46px; padding: 10px 18px; font: inherit; font-weight: 600; line-height: 1.3; text-align: center; border: 1px solid transparent; border-radius: 12px; cursor: pointer; text-decoration: none; background: var(--accent); color: var(--accent-fg); }
        .search .btn { min-height: 50px; }
        .btn.plain { background: var(--card); color: var(--fg); border-color: var(--line-strong); }
        .btn.wa { background: var(--wa); color: #fff; }

        main { flex: 1; padding-top: 26px !important; padding-bottom: 40px !important; }
        @media (min-width: 720px) { main { padding-top: 38px !important; padding-bottom: 60px !important; } }
        .topics { display: grid; gap: 16px; }
        @media (min-width: 720px) { .topics.two { grid-template-columns: 1fr 1fr; align-items: start; } }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 16px; box-shadow: var(--shadow); overflow: hidden; }
        .topic h2 { font-size: 18px; padding: 16px 18px 8px; }
        .list { list-style: none; padding: 0; }
        .list a { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 48px; padding: 10px 18px; color: var(--fg); text-decoration: none; border-top: 1px solid var(--line); }
        .list a:hover { background: var(--tint); }
        .list a:hover .t { text-decoration: underline; }
        .list a:focus-visible { outline-offset: -3px; }
        .list a > span { min-width: 0; overflow-wrap: anywhere; }
        .list svg.i { color: var(--muted); width: 16px; height: 16px; }
        .list .t { font-weight: 500; }
        .list.rich .t { display: block; font-weight: 600; }
        .list.rich .l { display: block; margin-top: 2px; color: var(--muted); font-size: 15px; line-height: 1.5; }
        .list.first li:first-child a { border-top: 0; }
        .all { display: flex; align-items: center; gap: 6px; min-height: 48px; padding: 10px 18px; border-top: 1px solid var(--line); font-weight: 600; font-size: 15px; text-decoration: none; }
        .crumbs { display: flex; flex-wrap: wrap; align-items: center; gap: 0 6px; margin: 0 0 6px; font-size: 14.5px; color: var(--muted); }
        .crumbs a { display: inline-flex; align-items: center; gap: 4px; min-height: 40px; text-decoration: none; }
        .crumbs svg.i { width: 14px; height: 14px; }
        .title { font-size: 25px; margin: 0 0 16px; }
        @media (min-width: 720px) { .title { font-size: 30px; } }
        .title + p { margin-bottom: 22px; }
        .none { padding: 20px 18px; }
        .none p { margin-top: 6px; color: var(--muted); }
        section + section, .topics + section, .card + section, .pages + section { margin-top: 26px; }
        .topics section + section { margin-top: 0; }
        .sub { font-size: 18px; margin: 0 0 10px; }
        .none .sub, .ways .sub { margin: 0; }
        .pages { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-top: 14px; font-size: 15px; color: var(--muted); }

        .answer { max-width: 720px; margin: 0 auto; }
        article { padding: 4px 18px 18px; font-size: 16.5px; line-height: 1.7; overflow-wrap: anywhere; }
        @media (min-width: 720px) { article { padding: 10px 30px 26px; } }
        article > * { margin: 14px 0 0; }
        article h2 { font-size: 20px; margin-top: 28px; }
        article h3, article h4, article h5, article h6 { font-size: 17.5px; margin-top: 22px; }
        article ul, article ol { padding-left: 22px; }
        article li + li { margin-top: 6px; }
        article li > ul, article li > ol { margin: 6px 0 0; }
        article blockquote { padding: 2px 0 2px 14px; border-left: 3px solid var(--line-strong); color: var(--muted); }
        article blockquote p { margin: 0; }
        article hr { border: 0; border-top: 1px solid var(--line); margin: 24px 0 0; }
        article code { font-size: .92em; background: var(--tint); padding: 2px 5px; border-radius: 5px; }
        article pre { overflow-x: auto; background: var(--tint); padding: 12px 14px; border-radius: 10px; }
        article pre code { background: none; padding: 0; }
        .scroll { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
        table { border-collapse: collapse; min-width: 100%; font-size: 15px; line-height: 1.5; }
        th, td { padding: 9px 12px; text-align: left; vertical-align: top; border-top: 1px solid var(--line); overflow-wrap: normal; }
        th { background: var(--tint); border-top: 0; font-weight: 600; }
        th.num, td.num { text-align: right; font-variant-numeric: tabular-nums; }
        th.mid, td.mid { text-align: center; }
        .toc { margin: 16px 18px 0; padding: 12px 16px; background: var(--tint); border-radius: 12px; font-size: 15px; }
        @media (min-width: 720px) { .toc { margin: 24px 30px 0; } }
        .toc strong { display: block; font-size: 14.5px; }
        .toc ul { list-style: none; padding: 0; margin-top: 2px; }
        .toc a { display: inline-block; padding: 7px 0; }
        .toc .in { padding-left: 16px; }
        .useful { padding: 16px 18px; border-top: 1px solid var(--line); background: var(--tint); }
        @media (min-width: 720px) { .useful { padding: 18px 30px; } }
        .useful form.ask { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; }
        .useful h2 { font-size: 16.5px; }
        .useful form.ask h2 { margin-right: auto; }
        .useful .two { display: flex; gap: 10px; }
        @media (max-width: 419px) { .useful .two { width: 100%; } .useful .two .btn { flex: 1; } }
        .useful form.more { margin-top: 12px; display: grid; gap: 10px; justify-items: start; }
        .thanks { display: flex; align-items: center; gap: 8px; color: var(--ok); font-weight: 600; }
        .hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
        .ways { padding: 18px; }
        @media (min-width: 720px) { .ways { padding: 22px 24px; } }
        .ways p { color: var(--muted); margin-top: 4px; }
        .ways .row { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 14px; }
        @media (max-width: 520px) { .ways .row .btn { width: 100%; } }
        .solo { max-width: 560px; margin: 0 auto; }
        footer { padding: 18px 16px 26px; text-align: center; color: var(--muted); font-size: 13.5px; }
        @media print { header.top, .hero, .useful, .ways, .crumbs, .toc, footer, section.more { display: none; } body { background: #fff; color: #000; } .card { border: 0; box-shadow: none; } article { padding: 0; } .scroll { overflow: visible; } }
    </style>
    @yield('head')
</head>
<body>
<a class="skip" href="#contenido">{{ __('Ir al contenido') }}</a>
@if ($page->preview)
    <p class="pv" role="note">@include('help._icon', ['name' => 'info']){{ __('Vista previa: así la ven tus clientes.') }}</p>
@endif
<header class="top">
    <div class="wrap">
        <a class="brand" href="{{ $page->url('', [], false) }}">
            @if ($logo)
                <img class="logo" src="{{ $logo }}" alt="{{ $business }}" referrerpolicy="no-referrer">
            @else
                <span>{{ $business }}</span>
            @endif
        </a>
        @if (is_string($site) && str_starts_with($site, 'https://'))
            <a class="away" href="{{ $site }}"@if ($page->preview) target="_blank"@endif rel="noopener">{{ __('Ir a la web') }}@include('help._icon', ['name' => 'site'])</a>
        @endif
    </div>
</header>
@yield('content')
<footer>{{ __('Página de ayuda con :brand', ['brand' => $poweredBy]) }}</footer>
</body>
</html>
