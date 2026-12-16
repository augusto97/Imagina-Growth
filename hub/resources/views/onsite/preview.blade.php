{{--
    Vista previa fiel de un widget (W1, 0.30.0; App\Domain\Onsite\Preview\WidgetPreview): una ficha de producto de ejemplo
    (o, sin tienda, la portada de un negocio de servicios: 0.61.0) con el widget pintado por el paquete del plugin. Va en el `srcdoc` de un iframe con sandbox (origen opaco). El guion
    con nonce corre antes del runtime: reemplaza fetch, sendBeacon, cookies y almacenamiento, así nada sale de aquí.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="{{ $csp }}">
<meta name="viewport" content="width=device-width, initial-scale=1">
@if ($brand)
<meta name="theme-color" content="{{ $brand }}">
@endif
<title>{{ $workspace->name }}</title>
<style>
    *{box-sizing:border-box}
    html,body{margin:0}
    body{font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#1f2937;background:#fff;--brand:{{ $brand ?? '#1f2937' }};--brand-text:{{ $brandText ?? '#ffffff' }}}
    .wrap{max-width:1120px;margin:0 auto;padding:0 20px}
    .hd{position:sticky;top:0;z-index:10;background:#fff;border-bottom:1px solid #e5e7eb}
    .hd .wrap{display:flex;align-items:center;gap:24px;height:64px}
    .logo{font-weight:700;font-size:18px;color:#111827;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:220px}
    .logo img{display:block;max-height:36px;max-width:160px}
    .nav{display:flex;gap:20px;font-size:14px;color:#4b5563;margin-left:auto}
    .cart{width:36px;height:36px;border-radius:50%;background:#f3f4f6;display:grid;place-items:center;font-size:12px;color:#4b5563}
    .crumbs{font-size:13px;color:#6b7280;margin:20px 0}
    .product{display:grid;grid-template-columns:1fr 1fr;gap:40px;align-items:start}
    .photo{aspect-ratio:1;border-radius:12px;background:linear-gradient(135deg,#f3f4f6,#e5e7eb);overflow:hidden}
    .photo img{width:100%;height:100%;object-fit:cover;display:block}
    h1{font-size:28px;line-height:1.2;margin:0 0 8px}
    .price{font-size:22px;font-weight:600;margin:0 0 20px}
    .bars span{display:block;height:10px;border-radius:5px;background:#f3f4f6;margin:0 0 10px}
    .buy{margin-top:16px;border:0;border-radius:10px;padding:14px 22px;font:inherit;font-weight:600;background:var(--brand);color:var(--brand-text);width:100%;max-width:320px}
    .slot{margin:32px 0}
    h2{font-size:20px;margin:48px 0 16px}
    .grid{display:grid;grid-template-columns:repeat(4,1fr);gap:20px}
    .card div{aspect-ratio:1;border-radius:10px;background:#f3f4f6;margin-bottom:10px}
    .card span{display:block;height:8px;border-radius:4px;background:#f3f4f6;margin-bottom:8px}
    .card span+span{width:60%}
    .text{margin:48px 0}
    footer{margin-top:64px;padding:32px 0;background:#f9fafb;color:#9ca3af;font-size:13px}
    .cta{border-radius:999px;padding:8px 16px;font-size:14px;font-weight:600;background:var(--brand);color:var(--brand-text);white-space:nowrap}
    .hero{display:grid;grid-template-columns:1.1fr .9fr;gap:40px;align-items:center;margin:32px 0 8px}
    .hero p.lead{font-size:17px;color:#4b5563;margin:0 0 20px}
    .hero .photo{aspect-ratio:4/3}
    .services{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}
    .service{border:1px solid #e5e7eb;border-radius:12px;padding:18px}
    .service i{display:block;width:36px;height:36px;border-radius:10px;background:#f3f4f6;margin-bottom:12px}
    .service span{display:block;height:8px;border-radius:4px;background:#f3f4f6;margin-bottom:8px}
    .service span+span{width:70%}
    #igr-preview-note{position:fixed;left:50%;bottom:96px;transform:translateX(-50%);z-index:2147483647;max-width:min(92vw,560px);padding:10px 14px;border-radius:10px;background:#111827;color:#fff;font-size:14px;line-height:1.4;box-shadow:0 8px 24px rgba(0,0,0,.25)}
    @media (max-width:700px){
        .nav{display:none}
        .hd .wrap{justify-content:space-between}
        .product{grid-template-columns:1fr;gap:20px}
        h1{font-size:22px}
        .grid{grid-template-columns:repeat(2,1fr);gap:14px}
        .hero{grid-template-columns:1fr;gap:20px}
        .services{grid-template-columns:1fr}
    }
</style>
</head>
<body>
<header class="hd">
    <div class="wrap">
        <span class="logo">@if ($logo)<img src="{{ $logo }}" alt="{{ $workspace->name }}">@else{{ $workspace->name }}@endif</span>
        @if ($service)
        <nav class="nav" aria-label="{{ __('Menú') }}"><span>{{ __('Inicio') }}</span><span>{{ __('Servicios') }}</span><span>{{ __('Nosotros') }}</span><span>{{ __('Contacto') }}</span></nav>
        <span class="cta" aria-hidden="true">{{ __('Agendar') }}</span>
        @else
        <nav class="nav" aria-label="{{ __('Menú') }}"><span>{{ __('Inicio') }}</span><span>{{ __('Tienda') }}</span><span>{{ __('Nosotros') }}</span><span>{{ __('Contacto') }}</span></nav>
        <span class="cart" aria-hidden="true">0</span>
        @endif
    </div>
</header>
<main class="wrap">
    @if ($service)
    {{-- Un negocio de servicios (0.61.0): la portada con un servicio destacado, sin precio ni carrito. --}}
    <section class="hero">
        <div>
            <h1>{{ $product['name'] }}</h1>
            <p class="lead">{{ __('Te atendemos con cita, sin filas y con un plan claro desde la primera visita.') }}</p>
            <div class="bars" aria-hidden="true"><span style="width:88%"></span><span style="width:72%"></span></div>
            <button type="button" class="buy">{{ __('Quiero mi cita') }}</button>
        </div>
        <div class="photo"></div>
    </section>
    @if ($slot)
        <div class="slot" data-igr-slot="{{ $slot }}" data-igr-ctx="{{ json_encode(['widgetId' => $widgetId]) }}"></div>
    @endif
    <h2>{{ __('Nuestros servicios') }}</h2>
    <div class="services" aria-hidden="true">
        @for ($i = 0; $i < 3; $i++)
            <div class="service"><i></i><span></span><span></span></div>
        @endfor
    </div>
    @else
    <p class="crumbs">{{ __('Inicio') }} / {{ __('Tienda') }} / {{ $product['name'] }}</p>
    <section class="product">
        <div class="photo">@if ($product['image'])<img src="{{ $product['image'] }}" alt="">@endif</div>
        <div>
            <h1>{{ $product['name'] }}</h1>
            <p class="price">{{ $product['price'] }}</p>
            <div class="bars" aria-hidden="true"><span></span><span style="width:92%"></span><span style="width:76%"></span><span style="width:84%"></span></div>
            <button type="button" class="buy">{{ __('Agregar al carrito') }}</button>
        </div>
    </section>
    @if ($slot)
        <div class="slot" data-igr-slot="{{ $slot }}" data-igr-ctx="{{ json_encode(['widgetId' => $widgetId]) }}"></div>
    @endif
    <h2>{{ __('También te puede gustar') }}</h2>
    <div class="grid" aria-hidden="true">
        @for ($i = 0; $i < 4; $i++)
            <div class="card"><div></div><span></span><span></span></div>
        @endfor
    </div>
    @endif
    <div class="text bars" aria-hidden="true">
        @for ($i = 0; $i < 8; $i++)
            <span style="width:{{ [96, 88, 92, 70, 94, 82, 90, 60][$i] }}%"></span>
        @endfor
    </div>
</main>
<footer><div class="wrap">{{ $workspace->name }}</div></footer>
<script type="application/json" id="igr-preview-data">{!! json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script nonce="{{ $nonce }}">
@verbatim
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('igr-preview-data').textContent);
    var S = data.sample;
    var here = location.origin + location.pathname;
    function memory() {
        var d = {};
        return {
            getItem: function (k) { return Object.prototype.hasOwnProperty.call(d, k) ? d[k] : null; },
            setItem: function (k, v) { d[k] = String(v); },
            removeItem: function (k) { delete d[k]; },
            clear: function () { d = {}; },
            key: function (i) { return Object.keys(d)[i] || null; },
            get length() { return Object.keys(d).length; }
        };
    }
    // Origen opaco: sin cookies ni almacenamiento del navegador. Todo queda en memoria y se pierde al recargar.
    try { Object.defineProperty(document, 'cookie', { configurable: true, get: function () { return data.cookie; }, set: function () {} }); } catch (e) {}
    ['localStorage', 'sessionStorage'].forEach(function (n) { try { Object.defineProperty(window, n, { configurable: true, value: memory() }); } catch (e) {} });
    try { Object.defineProperty(navigator, 'sendBeacon', { configurable: true, value: function () { return true; } }); } catch (e) {}
    window.open = function () { return null; };

    function reply(status, body, wait) {
        return new Promise(function (ok) {
            setTimeout(function () { ok(new Response(JSON.stringify(body), { status: status, headers: { 'Content-Type': 'application/json' } })); }, wait || 0);
        });
    }
    // Igual que SubmitWidget::message: sin cupón se quitan las frases con {{codigo}}.
    function fill(text, coupon, prize) {
        text = String(text || '');
        if (!coupon) text = text.replace(/[^.!?¡]*\{\{\s*codigo\s*\}\}[^.!?]*[.!?]?/g, '').trim();
        text = text.replace(/\{\{\s*codigo\s*\}\}/g, coupon ? coupon.code : '').replace(/\{\{\s*premio\s*\}\}/g, prize ? prize.label : '');
        return text || S.thanks;
    }
    function pick(list) {
        var total = 0, i, r;
        for (i = 0; i < list.length; i++) total += list[i].weight;
        r = Math.random() * total;
        for (i = 0; i < list.length; i++) { r -= list[i].weight; if (r < 0) return list[i]; }
        return list[0] || null;
    }
    function matches(match, answers) {
        for (var q in match) {
            var keys = [].concat(match[q] || []);
            if (keys.length && keys.indexOf(answers[q]) < 0) return false;
        }
        return true;
    }
    function result(body) {
        var out = { ok: true, double_opt_in: false };
        if (S.kind === 'spin_wheel') {
            var prize = pick(S.prizes);
            out.prize = prize ? { key: prize.key, label: prize.label } : null;
            out.coupon = prize && prize.coupon ? prize.coupon : null;
            out.message = prize && !prize.coupon ? (S.lose || S.loseDefault) : fill(S.success, out.coupon, prize);
            return out;
        }
        var outcome = null;
        var fields = body.fields || {};
        var contact = Object.keys(fields).some(function (k) { return !!fields[k]; });
        if (S.quiz) {
            var answers = body.answers || {};
            outcome = S.quiz.rules.filter(function (r) { return matches(r.match, answers); })[0] || S.quiz.fallback;
            out.products = outcome.products;
        }
        // Un quiz sin datos de contacto solo muestra su resultado (sin cupón).
        out.coupon = S.quiz && !contact ? null : S.coupon;
        out.message = fill(outcome && outcome.message ? outcome.message : S.success, out.coupon, null);
        return out;
    }
    window.fetch = function (input, init) {
        var url = String(typeof input === 'string' ? input : (input && input.url) || '').split('?')[0];
        if (/visitor\.json$/.test(url)) return reply(200, { known: false, returning: false, subscribed: {}, segments: [] });
        if (/\/submit$/.test(url)) {
            var body = {};
            try { body = JSON.parse((init && init.body) || '{}'); } catch (e) {}
            return reply(200, result(body), S.delay);
        }
        // «Recíbelo por WhatsApp» (popup 0.30.0): en la tienda avisa al hub del toque; aquí no sale nada.
        if (/\/whatsapp$/.test(url)) return reply(202, {});
        return reply(404, {});
    };

    // Los enlaces no navegan: un aviso dice a dónde llevarían en la tienda.
    var timer;
    function note(href) {
        var text = '';
        try {
            var u = new URL(href);
            if (/(^|\.)wa\.me$|whatsapp\.com$/.test(u.hostname)) {
                var msg = (u.searchParams.get('text') || '').split(here).join(data.productUrl);
                text = msg ? data.labels.wa.replace(':text', msg) : data.labels.waEmpty;
            } else text = data.labels.link.replace(':host', u.hostname);
        } catch (e) { return; }
        var el = document.getElementById('igr-preview-note');
        if (!el) {
            el = document.createElement('div');
            el.id = 'igr-preview-note';
            el.setAttribute('role', 'status');
            document.body.appendChild(el);
        }
        el.textContent = text;
        clearTimeout(timer);
        timer = setTimeout(function () { el.remove(); }, 6000);
    }
    document.addEventListener('click', function (ev) {
        var path = ev.composedPath ? ev.composedPath() : [];
        for (var i = 0; i < path.length; i++) {
            var a = path[i];
            if (a && a.tagName === 'A' && /^https?:/i.test(a.getAttribute('href') || '')) {
                ev.preventDefault();
                // Después de los oyentes del widget (el de WhatsApp agrega su referencia al hacer clic).
                setTimeout(function () { note(a.href); }, 0);
                return;
            }
        }
    }, true);

    window.igr = { push: function () { return 0; }, consent: function () { return { analytics: false, marketing: false }; }, flush: function () {} };
    window.igrConfig = data.config;
    window.igrPage = data.page;
    window.__igrWidgets = data.widgets;
})();
@endverbatim
</script>
<script src="{{ $runtime }}"></script>
</body>
</html>
