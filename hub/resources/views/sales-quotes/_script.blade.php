{{-- Lo cómodo: el total al marcar, la firma con el dedo, no mandar dos veces y enterarse de lo que cambia. Todo pasa también sin esto. --}}
<script nonce="{{ $nonce }}">
(function () {
    'use strict';
    var base = @json($base), pulse = @json($pulse), back = @json($back), waiting = @json($money['processing'] || ($back && $money['waiting'])), stamp = @json($stamp);
    var d = document, all = function (q, n) { return Array.prototype.slice.call((n || d).querySelectorAll(q)); }, one = function (q, n) { return (n || d).querySelector(q); };
    var form = one('#f-aceptar');

    /* Se mandan una vez. Al volver con «atrás» el botón sirve otra vez. */
    all('form[data-once]').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            if (e.defaultPrevented) { return; }
            var b = one('button:not([type=button])', f);
            if (f.getAttribute('data-sent')) { e.preventDefault(); return; }
            f.setAttribute('data-sent', '1');
            if (b) { b.setAttribute('data-text', b.textContent); b.textContent = b.getAttribute('data-busy') || b.textContent; b.setAttribute('aria-disabled', 'true'); }
        });
    });
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) { return; }
        all('form[data-sent]').forEach(function (f) {
            var b = one('button[data-text]', f);
            f.removeAttribute('data-sent');
            if (b) { b.textContent = b.getAttribute('data-text'); b.removeAttribute('aria-disabled'); }
        });
        look();
    });

    /* «Mandar otro» espera unos segundos: se ve cuántos. */
    all('button[data-wait]').forEach(function (b) {
        var end = Date.now() + Number(b.getAttribute('data-wait')) * 1000, text = b.textContent, count = setInterval(tick, 500);
        function tick() {
            var left = Math.ceil((end - Date.now()) / 1000);
            b.disabled = left > 0;
            b.textContent = left > 0 ? b.getAttribute('data-later').replace(':seconds', left) : text;
            if (left <= 0) { clearInterval(count); }
        }
        tick();
    });

    /* Marcar un opcional: la cuenta la hace el hub. */
    var boxes = all('input[name="con[]"]'), turn = 0;
    function recount() {
        var mine = ++turn, q = 'v=' + encodeURIComponent(form.elements.v.value);
        boxes.forEach(function (b) {
            b.closest('.opt').className = 'opt' + (b.checked ? ' on' : '');
            if (b.checked) { q += '&con%5B%5D=' + encodeURIComponent(b.value); }
        });
        fetch(base + '/total?' + q, { headers: { Accept: 'application/json' } }).then(function (r) { return r.ok ? r.json() : Promise.reject(); }).then(function (t) {
            if (mine !== turn) { return; }
            if (t.changed) { window.location.reload(); return; }
            all('[data-q=total]').forEach(function (n) { n.textContent = t.total; });
            all('[data-q=deposit]').forEach(function (n) { n.textContent = t.deposit || ''; });
            all('[data-q-row=deposit]').forEach(function (n) { n.hidden = !t.deposit; });
            one('[data-q=account]').innerHTML = t.html;
        }).catch(function () { if (mine === turn) { form.setAttribute('method', 'get'); form.setAttribute('action', base); form.noValidate = true; HTMLFormElement.prototype.submit.call(form); } });
    }
    if (form) { boxes.forEach(function (b) { b.addEventListener('change', recount); }); }

    /* La firma con el dedo. */
    var sign = one('[data-sign]');
    if (sign && window.HTMLCanvasElement) {
        var pad = one('[data-pad]', sign), box = one('.pad', sign), canvas = one('canvas', sign), missing = one('[data-missing]', sign), strokes = [], now = null;
        var pen = function (ctx, w, h, line) {
            ctx.lineWidth = line; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#0f172a'; ctx.fillStyle = '#0f172a';
            strokes.forEach(function (s) {
                ctx.beginPath();
                if (s.length === 1) { ctx.arc(s[0][0] * w, s[0][1] * h, line / 1.6, 0, 7); ctx.fill(); return; }
                s.forEach(function (p, i) { if (i) { ctx.lineTo(p[0] * w, p[1] * h); } else { ctx.moveTo(p[0] * w, p[1] * h); } });
                ctx.stroke();
            });
        };
        var draw = function () {
            var w = canvas.clientWidth, h = canvas.clientHeight, r = Math.min(window.devicePixelRatio || 1, 2);
            if (!w) { return; }
            if (canvas.width !== Math.round(w * r)) { canvas.width = Math.round(w * r); canvas.height = Math.round(h * r); }
            var ctx = canvas.getContext('2d');
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            pen(ctx, canvas.width, canvas.height, 2.6 * r);
            box.className = 'pad' + (strokes.length ? ' inked' : '');
        };
        var at = function (e) {
            var b = canvas.getBoundingClientRect(), p = e.touches ? e.touches[0] : e;
            return [Math.max(0, Math.min(1, (p.clientX - b.left) / b.width)), Math.max(0, Math.min(1, (p.clientY - b.top) / b.height))];
        };
        var down = function (e) { if (e.button) { return; } e.preventDefault(); now = [at(e)]; strokes.push(now); missing.hidden = true; if (e.pointerId !== undefined && canvas.setPointerCapture) { canvas.setPointerCapture(e.pointerId); } draw(); };
        var move = function (e) { if (now) { e.preventDefault(); now.push(at(e)); draw(); } };
        var up = function () { now = null; };
        (window.PointerEvent ? [['pointerdown', down], ['pointermove', move], ['pointerup', up], ['pointercancel', up]] : [['touchstart', down], ['touchmove', move], ['touchend', up], ['mousedown', down], ['mousemove', move], ['mouseup', up]])
            .forEach(function (h) { canvas.addEventListener(h[0], h[1], { passive: false }); });
        var ways = all('input[name=modo]', sign), field = one('input[name=firma]', form);
        var way = function (value, focus) {
            ways.forEach(function (w) { w.checked = w.value === value; w.parentNode.className = w.checked ? 'on' : ''; });
            pad.hidden = value !== 'dedo'; one('[data-typed]', sign).hidden = value === 'dedo'; draw();
            if (focus && value === 'nombre') { missing.hidden = true; }
        };
        ways.forEach(function (w) { w.addEventListener('change', function () { way(w.value, true); }); });
        one('[data-clear]', sign).addEventListener('click', function () { strokes = []; draw(); });
        window.addEventListener('resize', draw);
        sign.hidden = false;
        way(sign.getAttribute('data-mode') || (window.matchMedia && matchMedia('(pointer: coarse)').matches ? 'dedo' : 'nombre'));
        form.addEventListener('submit', function (e) {
            if (!ways[0].checked) { field.value = ''; return; }
            if (!strokes.length) { e.preventDefault(); e.stopImmediatePropagation(); missing.hidden = false; box.scrollIntoView({ block: 'center' }); return; }
            var out = d.createElement('canvas');
            out.width = 640; out.height = Math.round(640 * canvas.clientHeight / canvas.clientWidth);
            pen(out.getContext('2d'), out.width, out.height, 4.5);
            field.value = out.toDataURL('image/png');
        }, true);
    }

    /* El botón de abajo sobra cuando ya está a la vista el de aceptar. */
    var bar = one('[data-bar]'), end = one('#aceptar');
    if (bar && end && window.IntersectionObserver) { new IntersectionObserver(function (e) { bar.style.visibility = e[0].isIntersecting ? 'hidden' : ''; }, { rootMargin: '0px 0px -90px 0px' }).observe(end); }
    all('[data-print]').forEach(function (p) { p.hidden = false; one('button', p).addEventListener('click', function () { window.print(); }); });

    /* La abrió una persona: la página lleva un momento a la vista y alguien la toca. `QuoteVisit` decide si cuenta. */
    var told = false, seen = 0, touch = window.matchMedia && matchMedia('(pointer: coarse)').matches, gesture = '';
    function tell(how) {
        if (told) { return; }
        told = true;
        fetch(base + '/abierta', { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: '_t=' + encodeURIComponent(stamp) + '&como=' + how + '&celular=' + (touch ? 1 : 0) + '&robot=' + (navigator.webdriver ? 1 : 0) }).catch(function () {});
    }
    [['pointerdown', 'toque'], ['touchstart', 'toque'], ['pointermove', 'raton'], ['wheel', 'raton'], ['keydown', 'tecla']].forEach(function (g) {
        window.addEventListener(g[0], function (e) { if (e.isTrusted && !gesture) { gesture = g[1]; } }, { passive: true });
    });
    var clock = setInterval(function () {
        if (d.hidden) { return; }
        seen++;
        if (gesture && seen >= 2) { tell(gesture); } else if (touch && seen >= 8) { tell('lectura'); }
        if (told) { clearInterval(clock); }
    }, 1000);

    /* Lo que cambia mientras la tiene abierta: un pago que entra, una versión nueva. Nunca borra lo que está escribiendo. */
    var since = Date.now();
    function look() {
        fetch(base + '/estado' + (back ? '?volvio=1' : ''), { headers: { Accept: 'application/json' } }).then(function (r) { return r.ok ? r.json() : null; }).then(function (s) {
            var typing = (form && form.elements.nombre) || one('#codigo'), step = one('input[name=intento]');
            if (!s || s.pulse === pulse || (typing && (typing.value || d.activeElement === typing))) { return; }
            /* Lo que respondió a un formulario no se recarga: lo mandaría otra vez. */
            if (window.location.pathname === base) { window.location.reload(); } else { window.location.replace(base + (step ? '?codigo=' + step.value : '')); }
        }).catch(function () {});
    }
    if (waiting) { setInterval(function () { if (!d.hidden && Date.now() - since < 600000) { look(); } }, 5000); }
    d.addEventListener('visibilitychange', function () { if (!d.hidden) { since = Date.now(); look(); } });
})();
</script>
