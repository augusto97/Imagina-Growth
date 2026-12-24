{{--
    Lo que mejora con JavaScript (0.94.0): el correo toma su alto, el botón no se toca dos veces y el foco va a lo que pasó. Sin él todo funciona
    igual. En JavaScript antiguo, para los celulares viejos. Lo prueba `resources/js/features/approvals/publicPage.test.ts`.
--}}
<script nonce="{{ $nonce }}">
(function () {
    var CUT = 460;
    function each(list, fn) { for (var i = 0; i < list.length; i++) { fn(list[i]); } }

    each(document.querySelectorAll('iframe[data-mail]'), function (frame) {
        var box = frame.parentNode, more = box.nextElementSibling && box.nextElementSibling.querySelector('[data-more]'), full = 0, open = false, label = more ? more.textContent : '';
        function paint() {
            var long = full > CUT + 80;
            frame.style.height = (long && !open ? CUT : Math.max(full, 80)) + 'px';
            box.className = 'mail' + (long && !open ? ' cut' : '');
            if (more) { more.hidden = !long; more.textContent = open ? more.getAttribute('data-less') : label; more.setAttribute('aria-expanded', open ? 'true' : 'false'); }
        }
        function measure() {
            try {
                var doc = frame.contentDocument;
                if (!doc || !doc.body) { return; }
                full = Math.ceil(Math.max(doc.body.scrollHeight, doc.body.getBoundingClientRect().height)) + 2;
                doc.documentElement.style.overflowY = 'hidden';
                paint();
            } catch (e) { full = 0; }
        }
        frame.addEventListener('load', function () { measure(); setTimeout(measure, 600); setTimeout(measure, 2500); });
        window.addEventListener('resize', measure);
        if (more) { more.addEventListener('click', function () { open = !open; paint(); if (!open) { box.scrollIntoView({block: 'nearest'}); } }); }
        if (frame.contentDocument && frame.contentDocument.readyState === 'complete' && frame.contentDocument.URL !== 'about:blank') { measure(); }
    });

    var form = document.querySelector('[data-form]'), sent = false;
    if (form) {
        form.addEventListener('submit', function (e) {
            if (sent) { e.preventDefault(); return; }
            sent = true;
            var button = e.submitter || document.activeElement;
            if (button && button.className && /\bbtn\b/.test(button.className)) { button.setAttribute('aria-busy', 'true'); button.textContent = form.getAttribute('data-sending'); }
        });
        // Al volver atrás, el navegador muestra la página como estaba: se puede tocar otra vez.
        window.addEventListener('pageshow', function (e) { if (e.persisted) { window.location.reload(); } });
    }
    var focus = document.querySelector('[data-focus]');
    if (focus) { focus.focus(); }
})();
</script>
