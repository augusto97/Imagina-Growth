/*
 * El guion de la vista previa de widgets (resources/views/onsite/preview.blade.php, WidgetPreview): corre antes del
 * runtime del plugin y reemplaza fetch, sendBeacon, cookies y almacenamiento, así nada sale de la página. Es un archivo
 * aparte, no un guion en el HTML (0.67.0, F24): la vista previa va en un srcdoc que hereda la CSP del panel y un guion
 * en línea no correría. Lo sirve /onsite-preview/igr-preview.js (WidgetBundleController::boot).
 */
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
