{{-- Mejoras con JavaScript (la página funciona sin él): el mes y el día cambian sin recargar, la persona cambia sin botón, el formulario no se envía dos veces y cancelar pide confirmación. --}}
{{-- La vista previa del panel va en un marco sin scripts: ahí no se incluye (el navegador avisaría en la consola). --}}
@if (empty($preview))
<script>
    (function () {
        var errors = document.getElementById('form-errors');
        if (errors) { errors.focus(); }
        document.querySelectorAll('select[data-autosubmit]').forEach(function (s) {
            s.addEventListener('change', function () { s.form && s.form.submit(); });
        });
        function swap(url, push) {
            var box = document.querySelector('[data-picker]');
            if (!box || !window.fetch || !window.DOMParser) { window.location.href = url; return; }
            box.setAttribute('aria-busy', 'true');
            fetch(url, { headers: { 'Accept': 'text/html' }, credentials: 'same-origin' }).then(function (r) {
                if (!r.ok) { throw new Error(String(r.status)); }
                return r.text();
            }).then(function (html) {
                var next = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-picker]');
                if (!next) { throw new Error('picker'); }
                box.replaceWith(next);
                if (push) { history.pushState({ picker: true }, '', url); }
                var times = next.querySelector('#horarios');
                if (times && url.indexOf('dia=') > -1) { times.focus({ preventScroll: window.innerWidth >= 980 }); if (window.innerWidth < 980) { times.scrollIntoView({ behavior: 'smooth', block: 'start' }); } }
            }).catch(function () { window.location.href = url; });
        }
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
