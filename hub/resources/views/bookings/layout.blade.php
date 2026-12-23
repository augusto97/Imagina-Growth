<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="{{ $accent }}">
    <title>@yield('title') · {{ $business }}</title>
    {{-- Página pública de reservas (M18, 0.59.0 al estilo de Calendly): CSS propio y pequeño, sin fuentes ni librerías externas; se ve bien sin JavaScript. --}}
    <style>
        :root { color-scheme: light; --fg: #0f172a; --muted: #5b6878; --soft: #94a3b8; --bg: #f5f6f8; --card: #fff; --line: #e6e9ee; --line-strong: #cfd6df; --hover: #f8fafc;
            --accent: {{ $accent }}; --accent-fg: {{ $accentFg }}; --accent-soft: color-mix(in srgb, var(--accent) 10%, #fff); --accent-line: color-mix(in srgb, var(--accent) 35%, #fff);
            --accent-ink: color-mix(in srgb, var(--accent) 82%, #0f172a);
            --ok: #047857; --ok-soft: #ecfdf5; --err: #b91c1c; --err-soft: #fef2f2; --radius: 14px;
            --shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 12px 32px -18px rgba(15, 23, 42, .25); }
        * { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background: var(--bg); color: var(--fg); min-height: 100vh; }
        a { color: var(--accent-ink); }
        :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        svg.i { width: 16px; height: 16px; flex: none; }
        p { margin: 0 0 10px; }
        h1, h2, h3 { margin: 0; letter-spacing: -.01em; }
        .muted { color: var(--muted); }
        .small { font-size: 13px; }
        /* Un enlace suelto se toca sin apuntar: mide 40 px de alto. */
        .link { display: inline-flex; align-items: center; min-height: 40px; font-size: 14px; font-weight: 600; }

        .wrap { max-width: 1020px; margin: 0 auto; padding: 16px 12px 32px; }
        @media (min-width: 760px) { .wrap { padding: 40px 20px 48px; } }
        .pv { display: flex; align-items: center; justify-content: center; gap: 8px; margin: 0 auto 12px; max-width: max-content; padding: 6px 12px; border-radius: 999px; background: #0f172a; color: #fff; font-size: 12.5px; font-weight: 600; }

        /* La tarjeta: el resumen a la izquierda (arriba en el celular) y el paso a la derecha */
        .shell { background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; display: grid; grid-template-columns: minmax(0, 1fr); }
        .cover { grid-column: 1 / -1; height: 120px; background: var(--accent-soft) center / cover no-repeat; border-bottom: 1px solid var(--line); }
        @media (min-width: 760px) { .shell { grid-template-columns: 300px minmax(0, 1fr); min-height: 520px; } .cover { height: 160px; } }
        .side { padding: 18px 18px 16px; border-bottom: 1px solid var(--line); min-width: 0; }
        @media (min-width: 760px) { .side { padding: 24px 22px; border-bottom: 0; border-right: 1px solid var(--line); } }
        .pane { padding: 18px 16px 20px; min-width: 0; }
        @media (min-width: 760px) { .pane { padding: 24px 26px 26px; } }

        .biz { display: flex; align-items: center; gap: 10px; min-width: 0; margin: 0 0 14px; }
        .biz img { max-height: 40px; max-width: 180px; object-fit: contain; display: block; }
        .biz .mono { width: 34px; height: 34px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; background: var(--accent); color: var(--accent-fg); font-weight: 700; font-size: 15px; flex: none; }
        .biz .name { color: var(--muted); font-weight: 600; font-size: 14px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cover + .side .biz { margin-top: -44px; }
        .cover + .side .biz img, .cover + .side .biz .mono { background: var(--card); border: 3px solid var(--card); border-radius: 12px; box-shadow: 0 2px 8px rgba(15, 23, 42, .12); }
        .cover + .side .biz .mono { width: 52px; height: 52px; font-size: 20px; background: var(--accent); }
        .cover + .side .biz img { max-height: 56px; padding: 4px; }
        .cover + .side .biz .name { align-self: flex-end; }
        .back { display: inline-flex; align-items: center; gap: 4px; min-height: 40px; font-size: 14px; font-weight: 600; text-decoration: none; color: var(--muted); margin: -10px 0 2px; }
        .back:hover { color: var(--fg); }
        .side h1 { font-size: 21px; line-height: 1.25; }
        .meta { list-style: none; padding: 0; margin: 12px 0 0; display: grid; gap: 7px; font-size: 14px; color: #334155; }
        .meta li { display: flex; gap: 9px; align-items: flex-start; min-width: 0; }
        .meta li svg.i { color: var(--muted); margin-top: 2px; }
        .meta li span { min-width: 0; overflow-wrap: anywhere; }
        .meta .sub { display: block; color: var(--muted); font-size: 13px; }
        .meta .price { font-weight: 600; color: var(--fg); }
        .desc { color: var(--muted); font-size: 14px; margin: 14px 0 0; white-space: pre-line; }
        .chosen { margin: 16px 0 0; padding: 12px; border-radius: 12px; background: var(--accent-soft); border: 1px solid var(--accent-line); font-size: 14px; display: flex; gap: 10px; align-items: flex-start; }
        .chosen svg.i { color: var(--accent-ink); margin-top: 2px; }
        .chosen strong { display: block; }
        .chosen .link { margin: -2px 0 -10px; }

        .pane-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin: 0 0 14px; }
        .pane-head h2 { font-size: 17px; }
        .lead { color: var(--muted); font-size: 14px; margin: -6px 0 14px; white-space: pre-line; }

        /* Calendario del mes y horas del día */
        .picker { display: grid; gap: 18px; grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 980px) { .picker.has-times { grid-template-columns: minmax(0, 1fr) 236px; gap: 24px; } }
        .cal-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin: 0 0 8px; }
        .cal-head strong { font-size: 15px; }
        .arrows { display: flex; gap: 4px; }
        .arrow { width: 40px; height: 40px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; color: var(--accent-ink); background: var(--accent-soft); text-decoration: none; }
        .arrow:hover { background: color-mix(in srgb, var(--accent) 18%, #fff); }
        .arrow[aria-disabled="true"] { background: transparent; color: var(--soft); pointer-events: none; }
        table.month { width: 100%; border-collapse: separate; border-spacing: 2px; table-layout: fixed; }
        table.month th { font-size: 11.5px; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; padding: 2px 0 6px; }
        table.month td { padding: 0; text-align: center; }
        .d { position: relative; margin: 0 auto; width: 100%; max-width: 46px; aspect-ratio: 1; border-radius: 999px; display: flex; align-items: center; justify-content: center; font-size: 14.5px; color: var(--muted); text-decoration: none; }
        a.d { color: var(--accent-ink); background: var(--accent-soft); font-weight: 700; }
        a.d:hover { background: color-mix(in srgb, var(--accent) 20%, #fff); }
        a.d[aria-current="date"] { background: var(--accent); color: var(--accent-fg); }
        .d.today::after { content: ""; position: absolute; bottom: 5px; left: 50%; width: 4px; height: 4px; margin-left: -2px; border-radius: 999px; background: currentColor; }
        .tz { display: flex; align-items: center; gap: 6px; color: var(--muted); font-size: 13px; margin: 12px 0 0; }
        .empty { text-align: center; padding: 14px 10px; color: var(--muted); background: var(--bg); border-radius: 12px; font-size: 14px; margin: 10px 0 0; }
        .times h3 { font-size: 14.5px; margin: 0 0 2px; }
        .times .tz { margin: 0 0 8px; }
        .times-list { display: grid; gap: 6px; }
        @media (min-width: 980px) { .times-list { max-height: 392px; overflow-y: auto; padding-right: 4px; scrollbar-width: thin; } }
        .period { font-size: 12px; font-weight: 600; color: var(--muted); display: flex; align-items: center; gap: 6px; margin: 8px 0 2px; }
        .period svg.i { width: 14px; height: 14px; }
        .slots { display: grid; grid-template-columns: repeat(auto-fill, minmax(92px, 1fr)); gap: 6px; }
        @media (min-width: 980px) { .slots { grid-template-columns: 1fr 1fr; } }
        a.slot { display: flex; align-items: center; justify-content: center; min-height: 42px; border: 1px solid var(--accent-line); border-radius: 10px; font-weight: 600; font-size: 14.5px; color: var(--accent-ink); text-decoration: none; background: var(--card); transition: background .12s, border-color .12s; }
        a.slot:hover { border-color: var(--accent); background: var(--accent-soft); }
        a.slot[aria-current="true"] { background: var(--accent); color: var(--accent-fg); border-color: var(--accent); }
        .staff { display: flex; align-items: center; gap: 8px; }
        .staff label { font-size: 13px; font-weight: 600; color: var(--muted); white-space: nowrap; }
        .staff select { min-height: 44px; padding: 8px 10px; width: auto; max-width: 240px; font-size: 16px; }

        /* Formulario. Los campos van a 16 px: con menos, el iPhone hace zoom al tocarlos. */
        label.field { display: block; font-weight: 600; font-size: 13.5px; margin: 12px 0 5px; }
        label.field .opt { color: var(--muted); font-weight: 400; }
        input[type=text], input[type=tel], input[type=email], select, textarea { width: 100%; font: inherit; font-size: 16px; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--line-strong); background: var(--card); color: var(--fg); min-height: 44px; }
        input:focus, select:focus, textarea:focus { outline: 3px solid color-mix(in srgb, var(--accent) 28%, transparent); outline-offset: 0; border-color: var(--accent); }
        [aria-invalid="true"] { border-color: var(--err) !important; background: var(--err-soft); }
        textarea { min-height: 84px; resize: vertical; }
        .two { display: grid; gap: 0 12px; }
        @media (min-width: 640px) { .two { grid-template-columns: 1fr 1fr; } }
        .form { max-width: 560px; }
        .form > label.field:first-of-type { margin-top: 0; }
        .error { color: var(--err); font-size: 13px; margin: 5px 0 0; display: flex; gap: 6px; align-items: flex-start; }
        .alert { display: flex; gap: 10px; align-items: flex-start; border: 1px solid #fecaca; background: var(--err-soft); color: var(--err); border-radius: 10px; padding: 10px 12px; margin: 0 0 14px; font-size: 14px; }
        .info { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--line); background: var(--hover); color: #334155; border-radius: 10px; padding: 10px 12px; margin: 0 0 14px; font-size: 14px; }
        .alert svg.i, .info svg.i { margin-top: 2px; }
        .consents { margin: 14px 0 0; padding: 10px 12px; border-radius: 10px; background: var(--hover); border: 1px solid var(--line); }
        .consents p { margin: 0; font-size: 13px; font-weight: 600; }
        .check { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; color: var(--muted); margin: 10px 0 0; line-height: 1.45; }
        .check span { padding-top: 2px; }
        .check input { width: 24px; height: 24px; margin: 0; accent-color: var(--accent); flex: none; }
        .policy { margin: 14px 0 0; font-size: 13px; color: var(--muted); white-space: pre-line; border-left: 3px solid var(--line-strong); padding: 2px 0 2px 10px; }
        button, .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border: 0; border-radius: 10px; padding: 10px 16px; font: inherit; font-size: 15px; font-weight: 650; cursor: pointer; background: var(--accent); color: var(--accent-fg); text-decoration: none; min-height: 44px; white-space: nowrap; }
        button:disabled, .btn[aria-disabled="true"] { opacity: .55; cursor: not-allowed; }
        .block { width: 100%; }
        .btn.secondary, button.secondary { background: var(--card); color: var(--fg); border: 1px solid var(--line-strong); font-weight: 600; }
        .btn.secondary:hover, button.secondary:hover { background: var(--hover); }
        .btn.wa { background: #fff; color: #075e54; border: 1px solid #b7e4cf; font-weight: 600; }
        button.danger { background: transparent; color: var(--err); border: 1px solid #fecaca; font-weight: 600; }
        .submit { margin-top: 16px; }
        .submit .note { display: flex; gap: 8px; align-items: flex-start; color: var(--muted); font-size: 12.5px; margin: 10px 0 0; }
        .submit .note svg.i { margin-top: 2px; }

        /* La cita: confirmación y cambios */
        .hero { display: flex; gap: 12px; align-items: flex-start; margin: 0 0 16px; }
        .hero .mark { width: 40px; height: 40px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; background: var(--ok-soft); color: var(--ok); flex: none; }
        .hero .mark svg.i { width: 20px; height: 20px; stroke-width: 2.6; }
        .hero .mark.neutral { background: var(--hover); color: var(--muted); }
        .hero h2 { font-size: 19px; line-height: 1.3; }
        .hero p { color: var(--muted); margin: 3px 0 0; font-size: 14px; white-space: pre-line; }
        .ticket { display: flex; gap: 14px; align-items: center; padding: 14px; border: 1px solid var(--line); border-radius: 12px; }
        .date { width: 62px; border-radius: 10px; overflow: hidden; border: 1px solid var(--line); text-align: center; background: var(--card); flex: none; }
        .date small { display: block; background: var(--accent); color: var(--accent-fg); font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; padding: 3px 0; }
        .date strong { display: block; font-size: 22px; line-height: 1.25; padding: 3px 0 0; }
        .date span { display: block; font-size: 11px; color: var(--muted); padding: 0 0 5px; text-transform: capitalize; }
        .ticket .when { font-weight: 650; font-size: 15px; }
        .ticket .time { color: #334155; font-size: 14px; }
        .badge { display: inline-flex; align-items: center; gap: 5px; border-radius: 999px; padding: 2px 9px; font-size: 12px; font-weight: 650; background: var(--hover); color: var(--muted); border: 1px solid var(--line); margin-top: 6px; }
        .badge svg.i { width: 13px; height: 13px; }
        .badge.ok { background: var(--ok-soft); color: var(--ok); border-color: #a7f3d0; }
        .badge.off { background: var(--err-soft); color: var(--err); border-color: #fecaca; }
        .place { display: flex; gap: 10px; align-items: center; margin: 10px 0 0; padding: 10px 12px; border-radius: 10px; background: var(--hover); border: 1px solid var(--line); font-size: 14px; }
        .place svg.i { color: var(--muted); }
        .place span { min-width: 0; overflow-wrap: anywhere; flex: 1; }
        .place .link { white-space: nowrap; margin: -8px 0; }
        .block-title { font-size: 13px; font-weight: 650; color: var(--muted); margin: 18px 0 8px; }
        .row { display: flex; gap: 8px; flex-wrap: wrap; }
        .row > * { flex: 1 1 150px; }
        .row form { display: flex; }
        .row form button { flex: 1; }
        .next { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin: 18px 0 0; padding: 12px; border-radius: 10px; background: var(--accent-soft); border: 1px solid var(--accent-line); font-size: 14px; }
        footer { margin-top: 18px; text-align: center; color: var(--muted); font-size: 13px; }
        .solo { max-width: 520px; margin: 0 auto; text-align: center; padding: 32px 22px; }
        .solo .mark { width: 48px; height: 48px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; background: var(--hover); color: var(--muted); margin-bottom: 10px; }
        .solo h1 { font-size: 20px; margin-bottom: 6px; }
        .solo .biz { justify-content: center; }

        /* Servicios */
        .services { display: grid; grid-template-columns: minmax(0, 1fr); gap: 8px; }
        a.service { display: flex; gap: 12px; align-items: center; text-decoration: none; color: inherit; border: 1px solid var(--line); border-radius: 12px; padding: 13px 14px; transition: border-color .12s, background .12s; }
        a.service[aria-disabled="true"] { opacity: .7; }
        a.service[href]:hover { border-color: var(--accent-line); background: var(--hover); }
        .service .bar { width: 4px; align-self: stretch; border-radius: 999px; background: var(--accent); flex: none; }
        .service .body { min-width: 0; flex: 1; }
        .service strong { display: block; font-size: 15.5px; }
        .service .sub { color: var(--muted); font-size: 13.5px; display: flex; flex-wrap: wrap; gap: 4px 12px; margin-top: 2px; }
        .service .sub span { display: inline-flex; align-items: center; gap: 5px; min-width: 0; }
        .service .sub svg.i { width: 14px; height: 14px; }
        .service .text { color: var(--muted); font-size: 13.5px; margin-top: 4px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .service .go { color: var(--muted); }

        /* Paquetes (0.83.0): los que se venden y los que ya tiene */
        .packages { margin: 22px 0 0; }
        .packages h2 { font-size: 17px; }
        .packages > .muted { margin: 2px 0 10px; }
        .mine { margin: 0 0 20px; }
        .pack { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: center; border: 1px solid var(--line); border-radius: 12px; padding: 13px 14px; margin: 0 0 8px; }
        .mine .pack { border-color: var(--accent-line); background: var(--accent-soft); }
        .pack .mark svg.i { width: 20px; height: 20px; color: var(--accent-ink); display: block; }
        .pack .body { min-width: 0; flex: 1 1 220px; display: grid; gap: 2px; font-size: 13.5px; color: var(--muted); overflow-wrap: anywhere; }
        .mine .pack .body { flex-basis: 180px; }
        .pack .body strong { font-size: 15.5px; color: var(--fg); }
        .pack .body b { color: var(--fg); font-weight: 650; }
        .pack .save { color: var(--ok); font-weight: 600; }
        @media (max-width: 460px) { .pack .btn { flex: 1 1 100%; } }
        @media (prefers-reduced-motion: no-preference) { button, .btn { transition: filter .15s, background .15s; } button:hover:not(:disabled), .btn:not(.secondary):hover { filter: brightness(.96); } }
    </style>
    @yield('head')
</head>
<body>
<main class="wrap">
    @if (! empty($preview))
        <p class="pv">@include('bookings._icon', ['name' => 'info']){{ __('Vista previa: así se ve tu página. Desde aquí no se agenda.') }}</p>
    @endif
    @yield('content')
    <footer>{{ __('Reservas con :brand', ['brand' => $poweredBy]) }}</footer>
</main>
@yield('scripts')
</body>
</html>
