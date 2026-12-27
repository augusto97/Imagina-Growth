<!DOCTYPE html>
{{-- La vista previa del panel no corre scripts: se ve igual que en el celular de un cliente. --}}
<html lang="{{ $lang }}"@if ($preview ?? false) class="js"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="{{ $index ? 'index, follow' : 'noindex, nofollow' }}">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#f3f4f7" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0c0e13" media="(prefers-color-scheme: dark)">
    {{-- El número del caso no es un teléfono: el iPhone lo volvía un enlace para llamar. --}}
    <meta name="format-detection" content="telephone=no">
    <title>@yield('title'){{ $business !== '' ? ' · '.$business : '' }}</title>
    @yield('head')
    @unless ($preview ?? false)
        <script nonce="{{ $nonce }}">if (window.FormData && window.JSON && document.querySelector && document.addEventListener) { document.documentElement.className = 'js'; }</script>
    @endunless
    {{--
        Lo que ve el cliente de un caso (0.91.0). Un estilo propio y pequeño, sin fuentes ni archivos de afuera: abre en un celular viejo, en oscuro,
        sin JavaScript e impreso. El color del negocio va en los botones y en las marcas; `--edge` y `--mark` se ven sobre la tarjeta aunque su color
        sea muy claro o casi negro (`PublicCases::colors`).
    --}}
    <style>
        :root { --fg: #111827; --muted: #596273; --bg: #f3f4f7; --card: #ffffff; --line: #e1e5eb; --field: #868fa0; --soft: #f3f4f7; --ok: #04694e; --ok-soft: #e7f7f0; --warn: #854a0b; --warn-soft: #fdf3df; --err: #b42318; --err-soft: #fdeeec;
            --accent: {{ $colors['accent'] }}; --accent-fg: {{ $colors['text'] }}; --edge: {{ $colors['light']['edge'] }}; --mark: {{ $colors['light']['mark'] }}; color-scheme: light; }
        @media (prefers-color-scheme: dark) { :root { --fg: #eef0f4; --muted: #a7b0be; --bg: #0c0e13; --card: #14171f; --line: #2a303b; --field: #717b8c; --soft: #1c2029; --ok: #6ee0b4; --ok-soft: #0f2a22; --warn: #f6cf7a; --warn-soft: #2d2411; --err: #fca79f; --err-soft: #361b1b;
            --edge: {{ $colors['dark']['edge'] }}; --mark: {{ $colors['dark']['mark'] }}; color-scheme: dark; } }
        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body { margin: 0; min-height: 100vh; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background: var(--bg); color: var(--fg); }
        h1, h2, h3 { margin: 0; line-height: 1.25; letter-spacing: -.01em; overflow-wrap: break-word; }
        h1 { font-size: 24px; }
        h2 { font-size: 17px; }
        p { margin: 0; }
        a { color: inherit; text-underline-offset: 3px; }
        :focus-visible { outline: 3px solid var(--mark); outline-offset: 2px; }
        [hidden] { display: none !important; }
        .i { width: 20px; height: 20px; flex: none; }
        .sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .muted { color: var(--muted); }
        .small { font-size: 14px; }
        .intro { margin-top: 6px; }
        .text { white-space: pre-line; word-break: break-word; overflow-wrap: anywhere; }

        .wrap { max-width: 660px; margin: 0 auto; padding: 14px 12px 32px; }
        .brand { display: flex; align-items: center; min-height: 44px; margin: 0 4px 12px; font-weight: 600; font-size: 15px; }
        .brand img { display: block; max-height: 44px; max-width: 200px; }
        .mono { width: 36px; height: 36px; margin-right: 10px; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex: none; background: var(--accent); color: var(--accent-fg); box-shadow: inset 0 0 0 1px var(--edge); font-size: 16px; font-weight: 700; }
        /* Un logo casi siempre está hecho para fondo blanco. */
        @media (prefers-color-scheme: dark) { .brand img { background: #fff; padding: 6px 10px; border-radius: 10px; max-height: 50px; } }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 18px; padding: 20px 16px; margin: 0 0 12px; }
        .card > * + * { margin-top: 12px; }
        @media (min-width: 620px) { .wrap { padding-top: 28px; } .card { padding: 26px 28px; } h1 { font-size: 28px; } }

        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 48px; padding: 10px 20px; border: 1.5px solid var(--edge); border-radius: 12px; background: var(--accent); color: var(--accent-fg); font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; -webkit-appearance: none; appearance: none; }
        .btn .i { margin-right: 8px; }
        .btn.quiet { background: transparent; border-color: var(--field); color: var(--fg); }
        .btn.quiet:hover { background: var(--soft); }
        .btn[disabled] { opacity: .65; cursor: progress; }
        .btns { display: flex; flex-wrap: wrap; margin-right: -8px; margin-bottom: -8px; }
        .btns > * { margin: 0 8px 8px 0; }
        .link { display: inline-flex; align-items: center; min-height: 40px; padding: 0; border: 0; background: none; color: inherit; font: inherit; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }

        .field > label, legend { display: block; padding: 0; font-weight: 600; }
        .opt { color: var(--muted); font-weight: 400; }
        .hint { margin-top: 2px; color: var(--muted); font-size: 14px; }
        input[type=text], input[type=email], input[type=tel], textarea { display: block; width: 100%; min-height: 48px; margin-top: 6px; padding: 11px 13px; border: 1.5px solid var(--field); border-radius: 12px; background: var(--card); color: var(--fg); font: inherit; font-size: 16px; -webkit-appearance: none; appearance: none; }
        textarea { min-height: 128px; resize: vertical; }
        [aria-invalid=true] { border-color: var(--err) !important; }
        fieldset { min-width: 0; margin: 0; padding: 0; border: 0; }
        .err { margin-top: 6px; color: var(--err); font-size: 14.5px; font-weight: 500; }
        .err:empty { display: none; }
        .note { padding: 12px 14px; border-radius: 12px; background: var(--soft); }
        .note.ok { background: var(--ok-soft); color: var(--ok); }
        .note.warn { background: var(--warn-soft); color: var(--warn); }
        .note.bad { background: var(--err-soft); color: var(--err); }
        .note a { font-weight: 600; }
        .note ul { margin: 6px 0 0; padding-left: 20px; }
        .note li a { display: inline-block; padding: 8px 0; }

        /* Fotos: sin JavaScript se ve el botón del navegador; con JavaScript, la zona para tocar y la lista. */
        .drop { display: block; margin-top: 6px; padding: 14px; border: 1.5px dashed var(--field); border-radius: 12px; }
        .drop input { display: block; width: 100%; min-height: 40px; margin-top: 8px; color: var(--fg); font: inherit; font-size: 16px; }
        .drop-text { display: flex; align-items: center; }
        .drop-text .i { width: 24px; height: 24px; margin-right: 12px; color: var(--mark); }
        .drop-text strong { display: none; }
        .js .drop-text strong { display: block; }
        .js .drop { position: relative; }
        .js .drop input { position: absolute; top: 0; left: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; }
        .js .drop:focus-within { outline: 3px solid var(--mark); outline-offset: 2px; }
        .drop.full { display: none; }
        .files { list-style: none; margin: 4px 0 0; padding: 0; }
        .files:empty { display: none; }
        .files li { display: flex; align-items: center; min-height: 52px; padding: 6px 0; border-bottom: 1px solid var(--line); }
        .files li:last-child { border-bottom: 0; }
        .pic { display: flex; align-items: center; justify-content: center; flex: none; width: 40px; height: 40px; margin-right: 12px; border-radius: 8px; overflow: hidden; background: var(--soft); color: var(--muted); font-size: 11.5px; font-weight: 700; }
        .pic img { width: 100%; height: 100%; object-fit: cover; }
        .files .name { flex: 1; min-width: 0; }
        .files .name b { display: block; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .files .name span { display: block; color: var(--muted); font-size: 14px; }
        .files .bad .name span { color: var(--err); }
        .files .link { flex: none; min-width: 40px; margin-left: 14px; font-size: 14.5px; }

        .foot { margin: 0 4px; color: var(--muted); font-size: 14px; }
        .foot ul { list-style: none; margin: 0 0 6px; padding: 0; }
        .foot li a { display: inline-flex; align-items: center; min-height: 40px; padding: 4px 0; }
        .foot .by { margin-top: 10px; font-size: 13px; }
        .preview { margin: 0 0 12px; padding: 8px 14px; border-radius: 10px; background: #111827; color: #fff; font-size: 14px; text-align: center; }
        .js .nojs, .onlyjs { display: none !important; }
        .js .onlyjs { display: inline-flex !important; }
        .paper { display: none; }

        @media print {
            :root { --fg: #000; --muted: #444; --bg: #fff; --card: #fff; --line: #bbb; --soft: #fff; --ok: #000; --ok-soft: #fff; --warn: #000; --warn-soft: #fff; color-scheme: light; }
            body { min-height: 0; font-size: 11.5pt; }
            .wrap { max-width: none !important; padding: 0; }
            .brand img { background: none; padding: 0; }
            .card { padding: 0 0 12px; border: 0; border-bottom: 1px solid var(--line); border-radius: 0; }
            .noprint, .js .onlyjs { display: none !important; }
            .paper { display: block; margin: 0 0 12px; word-break: break-all; }
            .foot { margin: 0; }
            .brand { margin: 0 0 12px; }
        }
    </style>
    @yield('style')
</head>
<body>
<div class="wrap">
    @if ($preview ?? false)
        <p class="preview noprint" role="note">{{ __('Vista previa: así lo ve tu cliente. Aquí no se envía nada.') }}</p>
    @endif
    @if ($business !== '')
        <header class="brand">
            @if ($logo)
                <img src="{{ $logo }}" alt="{{ $business }}" referrerpolicy="no-referrer">
            @else
                <span class="mono noprint" aria-hidden="true">{{ $initial }}</span><span>{{ $business }}</span>
            @endif
        </header>
    @endif
    <main>
        @yield('content')
    </main>
    <footer class="foot">
        @yield('foot')
        @if ($poweredBy)
            <p class="by noprint">{{ __('Con :brand', ['brand' => $poweredBy]) }}</p>
        @endif
    </footer>
</div>
@yield('scripts')
</body>
</html>
