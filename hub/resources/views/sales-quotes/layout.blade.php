<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="{{ $colors['accent'] }}">
    <meta name="format-detection" content="telephone=no">
    <title>@yield('title') · {{ $business }}</title>
    <meta property="og:title" content="@yield('title') · {{ $business }}">
    <meta property="og:description" content="{{ __('Ábrela para ver qué incluye y responder.') }}">
    @if ($logo && str_starts_with($logo, 'https://'))<meta property="og:image" content="{{ $logo }}">@endif
    {{-- La cotización que ve el cliente (0.92.0): CSS propio y pequeño, sin fuentes ni librerías. Se lee sin JavaScript, en claro, en oscuro y en papel. Los tonos los calcula `QuotePalette`: los celulares viejos no conocen `color-mix`. --}}
    <style>
        :root { color-scheme: light dark; --fg: #0f172a; --muted: #55606f; --bg: #f4f5f7; --card: #fff; --sunken: #f8f9fb; --line: #e4e7ec; --line-strong: #c8cfd9;
            --accent: {{ $colors['accent'] }}; --on: {{ $colors['on'] }}; --ink: {{ $colors['ink'] }}; --soft: {{ $colors['soft'] }}; --tint: {{ $colors['line'] }};
            --ok: #047857; --ok-soft: #ecfdf5; --ok-line: #a7f3d0; --warn: #92400e; --warn-soft: #fffbeb; --warn-line: #fde68a; --err: #b91c1c; --err-soft: #fef2f2; --err-line: #fecaca;
            --shadow: 0 1px 2px rgba(15, 23, 42, .05), 0 14px 34px -22px rgba(15, 23, 42, .3); }
        @media (prefers-color-scheme: dark) { :root { --fg: #eef1f5; --muted: #a3adbb; --bg: #0d1117; --card: #161c27; --sunken: #1c2431; --line: #2a3342; --line-strong: #465266;
            --ink: {{ $colors['dark_ink'] }}; --soft: {{ $colors['dark_soft'] }}; --tint: {{ $colors['dark_line'] }};
            --ok: #6ee7b7; --ok-soft: #0f2a22; --ok-line: #1f5a46; --warn: #fcd34d; --warn-soft: #2b2210; --warn-line: #5f4a16; --err: #fca5a5; --err-soft: #2d1518; --err-line: #6b2a2f; --shadow: none; } }
        * { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; scroll-behavior: smooth; }
        body { margin: 0; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background: var(--bg); color: var(--fg); }
        a { color: var(--ink); }
        :focus-visible { outline: 3px solid var(--ink); outline-offset: 2px; }
        section:focus-visible { outline: 0; } /* a donde lleva «Aceptar»: no es un control */
        h1, h2, h3, p, dl, dd, ul { margin: 0; padding: 0; }
        ul { list-style: none; }
        h1 { font-size: 25px; line-height: 1.2; letter-spacing: -.015em; overflow-wrap: anywhere; }
        h2 { font-size: 17px; line-height: 1.35; letter-spacing: -.005em; }
        .sr { position: absolute; width: 1px; height: 1px; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; }
        .muted { color: var(--muted); }
        .small { font-size: 14px; }
        .pre { white-space: pre-line; overflow-wrap: anywhere; }
        .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        [hidden] { display: none !important; }
        svg.i { width: 18px; height: 18px; flex: none; }

        .wrap { max-width: 1000px; margin: 0 auto; padding: 14px 14px 28px; }
        .brand { display: flex; align-items: center; min-height: 44px; margin: 0 0 14px; }
        .brand img { max-height: 44px; max-width: 200px; object-fit: contain; display: block; }
        .brand .mono { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; background: var(--accent); color: var(--on); font-weight: 700; margin-right: 10px; flex: none; }
        .brand strong { font-size: 16px; overflow-wrap: anywhere; }
        .cols { display: grid; grid-template-columns: minmax(0, 1fr); grid-gap: 14px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 18px 16px; box-shadow: var(--shadow); min-width: 0; }
        .card > h2 { margin: 0 0 10px; }
        .intro { padding: 4px 2px 2px; }
        .kicker { font-size: 14px; color: var(--muted); font-weight: 600; margin: 0 0 4px; }
        .intro .for { color: var(--muted); margin: 6px 0 0; }

        .btn { display: flex; align-items: center; justify-content: center; width: 100%; min-height: 50px; padding: 12px 18px; border: 1px solid transparent; border-radius: 12px; font: inherit; font-weight: 650; line-height: 1.25; text-align: center;
            text-decoration: none; cursor: pointer; background: var(--accent); color: var(--on); -webkit-appearance: none; appearance: none; }
        .btn svg.i { margin-right: 8px; }
        .btn.quiet { background: transparent; border-color: var(--line-strong); color: var(--fg); font-weight: 600; }
        .btn.quiet:hover { background: var(--sunken); }
        .btn[aria-disabled="true"] { opacity: .65; cursor: progress; }
        .btn + .btn, form + .btn, .btn + form, form + form { margin-top: 8px; }
        .links { display: flex; flex-wrap: wrap; margin: 6px -8px -8px; }
        .link { display: inline-flex; align-items: center; min-height: 44px; padding: 0 8px; border: 0; background: none; color: var(--ink); font: inherit; font-size: 15px; font-weight: 600; text-decoration: none; cursor: pointer; }
        .link:hover { text-decoration: underline; }
        .link svg.i { margin-right: 6px; }

        .sum dt { color: var(--muted); font-size: 14px; }
        .sum .big dd { font-size: 33px; line-height: 1.15; font-weight: 750; letter-spacing: -.02em; }
        .sum .pair { display: flex; justify-content: space-between; align-items: baseline; margin: 10px 0 0; padding: 10px 0 0; border-top: 1px solid var(--line); }
        .sum .pair dt { flex: none; }
        .sum .pair dd { font-weight: 650; text-align: right; padding-left: 12px; }
        .sum .pair small { display: block; font-size: 13.5px; font-weight: 500; color: var(--muted); }
        .sum .pair small.soon { font-weight: 650; color: var(--warn); }
        .sum .go { margin: 16px 0 0; }

        .say { display: flex; align-items: flex-start; border: 1px solid var(--line); background: var(--sunken); border-radius: 14px; padding: 14px; margin: 14px 0 0; }
        .say > svg.i { width: 22px; height: 22px; margin: 1px 10px 0 0; color: var(--muted); }
        .say h2 { font-size: 17px; }
        .say p, .say ul { margin: 4px 0 0; font-size: 15px; }
        .say ul li { padding: 2px 0 2px 14px; position: relative; overflow-wrap: anywhere; }
        .say ul li::before { content: ""; position: absolute; left: 2px; top: 11px; width: 5px; height: 5px; border-radius: 5px; background: currentColor; opacity: .6; }
        .say.ok { background: var(--ok-soft); border-color: var(--ok-line); } .say.ok > svg.i, .say.ok h2 { color: var(--ok); }
        .say.warn { background: var(--warn-soft); border-color: var(--warn-line); } .say.warn > svg.i, .say.warn h2 { color: var(--warn); }
        .say.err { background: var(--err-soft); border-color: var(--err-line); } .say.err > svg.i, .say.err h2 { color: var(--err); }

        .line { display: flex; justify-content: space-between; align-items: flex-start; padding: 13px 0; border-top: 1px solid var(--line); }
        .line:first-child { border-top: 0; padding-top: 2px; }
        .line:last-child { padding-bottom: 2px; }
        .line .what { min-width: 0; overflow-wrap: anywhere; padding-right: 14px; flex: 1; }
        .line strong, .line b { font-weight: 650; }
        .line .detail, .line .calc { display: block; color: var(--muted); font-size: 14.5px; margin: 2px 0 0; }
        .line .cash { text-align: right; flex: none; max-width: 48%; }
        .line .cash s { display: block; color: var(--muted); font-size: 14px; }
        .line .what .save { display: block; color: var(--ok); font-size: 14px; font-weight: 600; margin-top: 3px; }
        .opt { display: flex; align-items: flex-start; border: 1px solid var(--line-strong); border-radius: 12px; padding: 13px 12px; margin: 8px 0 0; cursor: pointer; }
        .opt:hover { border-color: var(--ink); }
        .opt.on { border-color: var(--ink); background: var(--soft); }
        .opt input { width: 24px; height: 24px; margin: 1px 12px 0 0; flex: none; accent-color: var(--accent); }
        .opt .line { flex: 1; padding: 0; border: 0; }

        .rows > div { display: flex; justify-content: space-between; align-items: baseline; padding: 6px 0; }
        .rows dt { padding-right: 14px; min-width: 0; }
        .rows .total { border-top: 1px solid var(--line); margin-top: 6px; padding-top: 12px; font-size: 20px; font-weight: 750; }
        .rows > .total:first-child { border-top: 0; margin-top: 0; padding-top: 0; }
        .rows .save { color: var(--ok); font-weight: 600; }
        .rows .plan { color: var(--muted); }
        .rows .plan b { color: var(--fg); font-weight: 650; }

        .field { display: block; font-weight: 600; margin: 16px 0 6px; }
        input[type=text], input[type=tel] { width: 100%; font: inherit; font-size: 17px; padding: 12px 14px; min-height: 50px; border-radius: 12px; border: 1px solid var(--line-strong); background: var(--card); color: var(--fg); -webkit-appearance: none; appearance: none; }
        input.code { font-size: 26px; letter-spacing: .28em; text-align: center; max-width: 260px; font-weight: 650; }
        .link[disabled] { color: var(--muted); cursor: default; text-decoration: none; }
        .links form { margin: 0; }
        input[aria-invalid="true"], .pad[aria-invalid="true"] { border-color: var(--err); }
        .bad { color: var(--err); font-size: 14.5px; font-weight: 600; margin: 6px 0 0; }
        fieldset { border: 0; padding: 0; margin: 16px 0 0; min-width: 0; }
        legend { font-weight: 600; padding: 0; margin: 0 0 6px; }
        .ways { display: flex; border: 1px solid var(--line-strong); border-radius: 12px; overflow: hidden; }
        .ways label { flex: 1; position: relative; display: flex; align-items: center; justify-content: center; min-height: 46px; padding: 6px 10px; font-size: 15px; font-weight: 600; text-align: center; cursor: pointer; }
        .ways label + label { border-left: 1px solid var(--line-strong); }
        .ways input { position: absolute; opacity: 0; width: 100%; height: 100%; left: 0; top: 0; margin: 0; cursor: pointer; }
        .ways input:checked + span { color: var(--ink); }
        .ways label.on { background: var(--soft); }
        .ways label:focus-within { outline: 3px solid var(--ink); outline-offset: -3px; }
        .pad { position: relative; margin: 10px 0 0; border: 1px dashed var(--line-strong); border-radius: 12px; background: #fff; }
        .pad canvas { display: block; width: 100%; height: 170px; touch-action: none; border-radius: 12px; cursor: crosshair; }
        .pad span { position: absolute; left: 0; right: 0; bottom: 14px; text-align: center; color: #64748b; font-size: 14px; pointer-events: none; }
        .pad.inked span { display: none; }
        .reasons label { display: flex; align-items: center; min-height: 46px; padding: 6px 0; border-top: 1px solid var(--line); cursor: pointer; }
        .reasons label:first-of-type { border-top: 0; }
        .reasons input { width: 22px; height: 22px; margin: 0 12px 0 0; accent-color: var(--accent); flex: none; }
        details > summary { list-style: none; cursor: pointer; }
        details > summary::-webkit-details-marker { display: none; }
        details[open] > summary.btn { background: var(--sunken); }

        .stamp { border: 1px solid var(--ok-line); }
        .stamp img { display: block; max-width: 260px; width: 100%; height: auto; margin: 10px 0 0; background: #fff; border-radius: 10px; }
        .stamp dl > div { padding: 6px 0; }
        .stamp dt { color: var(--muted); font-size: 14px; }
        .stamp dd { font-weight: 600; overflow-wrap: anywhere; }
        .stamp .mark { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 14.5px; font-weight: 500; }

        .bar { position: -webkit-sticky; position: sticky; bottom: 0; z-index: 3; margin: 14px -14px -28px; padding: 10px 14px calc(10px + env(safe-area-inset-bottom)); background: var(--card); border-top: 1px solid var(--line); display: flex; align-items: center; box-shadow: 0 -8px 24px -18px rgba(15, 23, 42, .5); }
        .bar .t { flex: 1; min-width: 0; padding-right: 12px; }
        .bar .t small { display: block; color: var(--muted); font-size: 13px; line-height: 1.2; }
        .bar .t b { font-size: 19px; line-height: 1.25; }
        .bar .btn { width: auto; flex: none; padding: 12px 22px; }
        .team { display: flex; align-items: flex-start; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 12px; margin: 0 0 14px; font-size: 14.5px; }
        .team svg.i { margin: 2px 8px 0 0; }
        footer { text-align: center; color: var(--muted); font-size: 14px; margin: 22px 0 0; overflow-wrap: anywhere; }
        footer p + p { margin-top: 4px; }
        .solo { max-width: 460px; margin: 32px auto 0; text-align: center; padding: 34px 22px; }
        .solo p { margin: 8px 0 0; color: var(--muted); }
        .solo .btn { margin: 18px 0 0; }

        .wide { display: none; }

        @media (min-width: 900px) {
            .wide { display: flex; }
            .narrow { display: none; }
            .wrap { padding: 32px 24px 48px; }
            h1 { font-size: 30px; }
            .cols { grid-template-columns: minmax(0, 1fr) 330px; grid-column-gap: 24px; }
            .cols > * { grid-column: 1; }
            .cols > .side { grid-column: 2; grid-row: 1 / span 12; align-self: start; position: -webkit-sticky; position: sticky; top: 24px; }
            .card { padding: 22px; }
            .bar { display: none; }
            .form { max-width: 520px; }
        }
        @media (prefers-reduced-motion: reduce) { html { scroll-behavior: auto; } }
        .fine { display: none; }
        @media (hover: hover) and (pointer: fine) { .touch { display: none; } .fine { display: inline; } }
        @media print {
            :root { --fg: #000; --muted: #444; --bg: #fff; --card: #fff; --sunken: #fff; --line: #ccc; --line-strong: #999; --ink: #000; --soft: #fff; --ok: #000; --ok-soft: #fff; --ok-line: #999; --warn: #000; --warn-soft: #fff; --warn-line: #999; --shadow: none; color-scheme: light; }
            @page { margin: 16mm; }
            body { font-size: 11pt; }
            .no-print, .bar, .team, .btn, .links, footer .by { display: none !important; }
            .wrap { max-width: none; padding: 0; }
            .cols { display: block; }
            .card { border: 0; border-radius: 0; padding: 0; margin: 0 0 14pt; }
            .side { position: static; }
            .line, .stamp, .rows { break-inside: avoid; page-break-inside: avoid; }
            .opt input { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>
<main class="wrap">
    @yield('content')
</main>
@yield('scripts')
</body>
</html>
