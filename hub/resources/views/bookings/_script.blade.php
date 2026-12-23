{{-- Mejoras con JavaScript (la página funciona sin él): el mes y el día cambian sin recargar, la persona cambia sin botón, el formulario no se envía dos veces y cancelar pide confirmación. --}}
{{-- La vista previa del panel va en un marco sin scripts: ahí no se incluye (el navegador avisaría en la consola). --}}
@if (empty($preview))
<script>
    (function () {
        var errors = document.getElementById('form-errors');
        if (errors) { errors.focus(); }
        // Lo que cambia sin recargar se dice con esta línea: una región viva que llega con el cambio no se lee.
        var status = document.createElement('p');
        if (document.querySelector('[data-picker]')) {
            status.className = 'sr';
            status.setAttribute('role', 'status');
            status.setAttribute('data-picker-status', '');
            document.body.appendChild(status);
        }
        var turn = 0;
        // `stay`: el foco no se mueve (cambió la persona). Si estaba en una flecha, sigue en ella; si ya no hay más meses, en el nombre del mes.
        function swap(url, push, stay) {
            var box = document.querySelector('[data-picker]');
            if (!box || !window.fetch || !window.DOMParser) { window.location.href = url; return; }
            var mine = ++turn;
            var focused = box.contains(document.activeElement) ? document.activeElement : null;
            var dir = focused ? focused.getAttribute('data-dir') : null;
            box.setAttribute('aria-busy', 'true');
            fetch(url, { headers: { 'Accept': 'text/html' }, credentials: 'same-origin' }).then(function (r) {
                if (!r.ok) { throw new Error(String(r.status)); }
                return r.text();
            }).then(function (html) {
                if (mine !== turn) { return; }
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var next = doc.querySelector('[data-picker]');
                if (!next) { throw new Error('picker'); }
                document.querySelector('[data-picker]').replaceWith(next);
                doc.querySelectorAll('[data-live]').forEach(function (el) {
                    var old = document.querySelector('[data-live="' + el.getAttribute('data-live') + '"]');
                    if (old) { old.replaceWith(el); }
                });
                if (push) { history.pushState({ picker: true }, '', url); }
                status.textContent = next.getAttribute('data-status') || '';
                if (stay) { return; }
                var who = document.querySelector('select[data-autosubmit]'), then = doc.querySelector('select[data-autosubmit]');
                if (who && then) { who.value = then.value; }
                var times = next.querySelector('#horarios');
                if (push && times && url.indexOf('dia=') > -1) {
                    times.focus({ preventScroll: window.innerWidth >= 980 });
                    if (window.innerWidth < 980) { times.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
                } else if (focused) {
                    var to = (dir && next.querySelector('[data-dir="' + dir + '"]')) || next.querySelector('[data-month]');
                    if (to) { to.focus({ preventScroll: true }); }
                }
            }).catch(function () { if (mine === turn) { window.location.href = url; } });
        }
        // «¿Con quién?» cambia el calendario ahí mismo, con el mes y el día que se ven. Con el teclado se pasa por varias personas: se pide la última.
        document.querySelectorAll('select[data-autosubmit]').forEach(function (s) {
            var wait;
            s.addEventListener('change', function () {
                clearTimeout(wait);
                wait = setTimeout(function () {
                    if (!s.form) { return; }
                    var query = new URLSearchParams(new FormData(s.form)), now = new URLSearchParams(window.location.search);
                    ['mes', 'dia'].forEach(function (k) { if (now.get(k)) { query.set(k, now.get(k)); } });
                    swap(s.form.getAttribute('action').split('?')[0] + '?' + query.toString(), true, true);
                }, 300);
            });
        });
        document.addEventListener('click', function (e) {
            var a = e.target instanceof Element ? e.target.closest('a[data-nav]') : null;
            if (!a || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) { return; }
            e.preventDefault();
            swap(a.href.split('#')[0], true);
        });
        window.addEventListener('popstate', function () { if (document.querySelector('[data-picker]')) { swap(window.location.href, false); } });
        document.querySelectorAll('form[data-once]').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) { e.preventDefault(); return; }
                var b = form.querySelector('button[type=submit]');
                if (!b) { return; }
                if (b.dataset.sent) { e.preventDefault(); return; }
                b.dataset.sent = '1';
                if (b.dataset.busy) { b.textContent = b.dataset.busy; }
            });
        });
    })();
</script>
@endif
