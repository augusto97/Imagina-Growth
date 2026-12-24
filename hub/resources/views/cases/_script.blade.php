{{--
    Lo que mejora con JavaScript (0.91.0): cada foto sube sola y con su avance, lo escrito se guarda en la pestaña y, si se corta la red, no se pierde
    nada. Sin él todo funciona igual con los formularios de siempre. Va sin directivas de Blade adentro (los textos llegan en `data-texts`) y en
    JavaScript antiguo, para los celulares viejos. Lo prueba `resources/js/features/cases/form/publicPage.test.ts`.
--}}
<script nonce="{{ $nonce }}">
(function () {
    var MB = 1048576, FRESH = 5 * 3600000; // lo que se subió dura seis horas
    function each(list, fn) { for (var i = 0; i < list.length; i++) { fn(list[i], i); } }
    function put(text, values) { for (var k in values) { text = text.split(':' + k).join(String(values[k])); } return text; }
    function byId(id) { return document.getElementById(id); }
    function make(tag, className, text) { var el = document.createElement(tag); if (className) { el.className = className; } if (text) { el.textContent = text; } return el; }
    function parse(text) { try { return JSON.parse(text); } catch (e) { return null; } }

    /** Envía y avisa: `done(estado, respuesta)`, con 0 si no hubo red. */
    function post(url, data, done, progress) {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.timeout = 180000;
        if (progress && xhr.upload) { xhr.upload.onprogress = function (e) { if (e.lengthComputable) { progress(Math.min(99, Math.round(e.loaded / e.total * 100))); } }; }
        xhr.onload = function () { done(xhr.status, parse(xhr.responseText)); };
        xhr.onerror = xhr.ontimeout = xhr.onabort = function () { done(0, null); };
        xhr.send(data);
        return xhr;
    }

    /** La foto más liviana, en un formato que todos abren. `done(null)`: este navegador no la sabe leer. */
    function shrink(file, done) {
        if (!/^image\//.test(file.type) || !window.createImageBitmap || !window.HTMLCanvasElement || !HTMLCanvasElement.prototype.toBlob) { done(/^image\/hei[cf]/.test(file.type) ? null : file); return; }
        createImageBitmap(file).then(function (bitmap) {
            var scale = Math.min(1, 1800 / Math.max(bitmap.width, bitmap.height)), canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * scale); canvas.height = Math.round(bitmap.height * scale);
            var ctx = canvas.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            canvas.toBlob(function (blob) { done(blob && (blob.size < file.size || !/^image\/(jpeg|png|webp)$/.test(file.type)) ? blob : file); }, 'image/jpeg', 0.85);
        }, function () { done(/^image\/(jpeg|png|webp)$/.test(file.type) ? file : null); });
    }

    function enhance(form) {
        var T = parse(form.getAttribute('data-texts')) || {}, button = form.querySelector('[data-send]'), say = form.querySelector('[data-say]'), stamp = form.querySelector('[name=t]');
        var label = button.innerHTML, sending = false, wanted = false, jobs = [], draftKey = form.getAttribute('data-draft');
        var field = form.querySelector('[data-files]'), input = field && field.querySelector('input[type=file]'), list = field && field.querySelector('.files'), drop = field && field.querySelector('.drop');
        var fileError = field && field.querySelector('.err'), max = field ? parseInt(field.getAttribute('data-max'), 10) : 0, maxMb = field ? parseInt(field.getAttribute('data-mb'), 10) : 0;

        /* --- Archivos: suben de uno en uno; con mala señal, varios a la vez se estorban. --- */
        function pending() { return jobs.filter(function (j) { return j.state === 'wait' || j.state === 'up'; }).length; }
        function failed() { return jobs.filter(function (j) { return j.state === 'bad'; }); }
        function room() { drop.className = 'drop' + (jobs.length >= max ? ' full' : ''); }
        function paint(job) {
            job.row.className = job.state === 'bad' ? 'bad' : '';
            job.note.textContent = job.text;
            job.again.hidden = !(job.state === 'bad' && job.retry);
        }
        function set(job, state, text, retry) { job.state = state; job.text = text; job.retry = !!retry; paint(job); }
        function row(name) {
            var job = {name: name, state: 'wait', key: '', text: ''}, info = make('span', 'name');
            job.row = make('li'); job.note = make('span'); job.pic = make('span', 'pic', (/\.(\w{1,4})$/.exec(name) || ['', ''])[1].toUpperCase());
            info.appendChild(make('b', '', name)); info.appendChild(job.note); job.pic.setAttribute('aria-hidden', 'true'); job.row.appendChild(job.pic); job.row.appendChild(info);
            job.again = make('button', 'link', T.retry); job.again.type = 'button'; job.again.setAttribute('aria-label', T.retry + ': ' + name);
            job.again.onclick = function () { set(job, 'wait', put(T.uploading, {percent: 0})); tell(''); next(); };
            var off = make('button', 'link', T.remove); off.type = 'button'; off.setAttribute('aria-label', T.remove + ': ' + name);
            off.onclick = function () { drops(job); save(); tell(''); input.focus(); go(); };
            job.row.appendChild(job.again); job.row.appendChild(off);
            list.appendChild(job.row); jobs.push(job); room();
            return job;
        }
        function drops(job) {
            jobs = jobs.filter(function (j) { return j !== job; });
            if (job.xhr) { var x = job.xhr; job.xhr = null; x.abort(); }
            if (job.row.parentNode) { job.row.parentNode.removeChild(job.row); }
            room();
        }
        function ready(job, key, size, locked) {
            job.key = key; job.size = size; job.locked = locked;
            var hidden = make('input'); hidden.type = 'hidden'; hidden.name = 'files[]'; hidden.value = key; job.row.appendChild(hidden);
            set(job, 'ok', locked ? T.locked : size + ' · ' + T.ready);
        }
        function next() {
            var job = jobs.filter(function (j) { return j.state === 'wait'; })[0];
            if (!job || jobs.some(function (j) { return j.state === 'up'; })) { if (!pending()) { save(); go(); } return; }
            set(job, 'up', put(T.uploading, {percent: 0}));
            shrink(job.file, function (light) {
                if (jobs.indexOf(job) < 0) { next(); return; }
                var wrong = light === null ? T.heic : light.size > maxMb * MB ? T.big : '';
                if (wrong) { set(job, 'bad', wrong); next(); return; }
                if (/^image\//.test(light.type) && window.URL && URL.createObjectURL) {
                    var img = make('img'); img.alt = ''; img.src = URL.createObjectURL(light);
                    img.onload = function () { URL.revokeObjectURL(img.src); job.pic.textContent = ''; job.pic.appendChild(img); };
                }
                send(job, light, true);
            });
        }
        function send(job, file, fresh) {
            var data = new FormData();
            data.append('t', stamp.value);
            data.append('file', file, file === job.file ? job.name : job.name.replace(/\.\w+$/, '') + '.jpg');
            job.xhr = post(form.getAttribute('data-upload'), data, function (status, body) {
                if (job.xhr === null) { next(); return; } // la quitaron
                job.xhr = null;
                if (status === 200 && body && body.key) { ready(job, body.key, body.size, body.locked); }
                else if (status === 409 && body && body.stamp && fresh) { stamp.value = body.stamp; send(job, file, false); return; }
                else if (body && (body.error || body.notice)) { set(job, 'bad', body.error || body.notice, status === 429); }
                else { set(job, 'bad', status === 413 ? T.big : T.lost, status !== 413); }
                next();
            }, function (percent) { set(job, 'up', put(T.uploading, {percent: percent})); });
        }
        if (input) {
            // Los que ya habían subido cuando el formulario volvió sin JavaScript a medias.
            each(list.querySelectorAll('li'), function (li) {
                var key = li.querySelector('input').value, name = li.querySelector('b').textContent, size = li.querySelector('.name span').textContent.split(' · ')[0];
                li.parentNode.removeChild(li);
                ready(row(name), key, size, false);
            });
            input.addEventListener('change', function () {
                var files = input.files, left = max - jobs.length;
                fileError.textContent = files.length > left ? T.many : '';
                each(files, function (file, i) {
                    if (i >= left) { return; }
                    var job = row(file.name);
                    job.file = file;
                    if (/^image\//.test(file.type) || file.type === 'application/pdf' || file.type === '') { set(job, 'wait', put(T.uploading, {percent: 0})); } else { set(job, 'bad', T.type); }
                });
                input.value = '';
                next();
            });
            // Volvió la señal: lo que no alcanzó a subir sigue solo.
            window.addEventListener('online', function () { each(failed(), function (j) { if (j.retry) { set(j, 'wait', put(T.uploading, {percent: 0})); } }); next(); });
        }

        /* --- Lo escrito se queda en esta pestaña hasta que se envía. --- */
        function named(fn) { each(form.querySelectorAll('input[name], textarea[name]'), function (el) { if (!/^(hidden|file)$/.test(el.type) && el.name !== 'website') { fn(el); } }); }
        function save() {
            try {
                var out = {at: Date.now(), t: stamp.value, v: {}, files: jobs.filter(function (j) { return j.state === 'ok'; }).map(function (j) { return [j.name, j.key, j.size, j.locked]; })};
                named(function (el) { if (el.type !== 'radio' || el.checked) { out.v[el.name] = el.value; } });
                sessionStorage.setItem(draftKey, JSON.stringify(out));
            } catch (e) { /* sin almacenamiento: no se guarda */ }
        }
        function clear() { try { sessionStorage.removeItem(draftKey); } catch (e) { /* nada */ } }
        function restore() {
            var old = null, written = false;
            try { old = parse(sessionStorage.getItem(draftKey) || 'null'); } catch (e) { /* nada */ }
            named(function (el) { written = written || (el.type !== 'radio' && el.id !== 'order' && el.value !== ''); });
            if (!old || !old.v || written) { return; }
            named(function (el) { var v = old.v[el.name]; if (typeof v === 'string') { if (el.type === 'radio') { el.checked = el.checked || el.value === v; } else if (!el.value) { el.value = v; } } });
            if (Date.now() - old.at < FRESH) {
                stamp.value = old.t || stamp.value;
                each(input && !jobs.length ? old.files || [] : [], function (f) { ready(row(f[0]), f[1], f[2], f[3]); });
            }
        }

        /* --- Enviar --- */
        function tell(text) { say.textContent = text; }
        function busy(on, text) { sending = on; button.disabled = on; if (on) { button.textContent = text; } else { button.innerHTML = label; } }
        function mark(el, id, message) {
            var p = byId(id);
            if (p) { p.textContent = message; }
            each(el ? [el] : [], function (x) { if (message) { x.setAttribute('aria-invalid', 'true'); } else { x.removeAttribute('aria-invalid'); } });
        }
        /** Los errores en su campo, y el foco en el primero. */
        function show(errors) {
            var first = null;
            each(form.querySelectorAll('.err[id]'), function (p) {
                var name = p.id.replace(/-error$/, ''), el = name === 'kind' ? null : byId(name), message = errors[name === (input && input.id) ? 'files' : name] || '';
                mark(el, p.id, message);
                if (message && !first) { first = name === 'kind' ? form.querySelector('[name=kind]') : el; }
            });
            if (!first) { return false; }
            var calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches, box = first.type === 'radio' ? first.parentNode : first;
            try { box.scrollIntoView({block: 'center', behavior: calm ? 'auto' : 'smooth'}); first.focus({preventScroll: true}); } catch (e) { first.focus(); }
            tell(T.check);
            return true;
        }
        function missing() {
            var errors = {};
            each(form.querySelectorAll('[data-need]'), function (el) {
                var radio = el.querySelector && el.querySelector('[type=radio]'), other = el.getAttribute('data-or') && byId(el.getAttribute('data-or'));
                var filled = radio ? !!form.querySelector('[name=' + radio.name + ']:checked') : el.value.replace(/\s/g, '') !== '' || (other && other.value.replace(/\s/g, '') !== '') || (el.hasAttribute('data-files-too') && jobs.length > 0);
                if (!filled) { errors[radio ? radio.name : el.id] = el.getAttribute('data-need'); }
            });
            return errors;
        }
        /** Si ya se tocó «Enviar» y los archivos terminaron, sigue. */
        function go() {
            if (!wanted || pending()) { return; }
            wanted = false; busy(false);
            var bad = failed()[0];
            if (bad) { tell(T.stuck); (bad.retry ? bad.again : bad.row.lastChild.tagName === 'BUTTON' ? bad.row.lastChild : input).focus(); return; }
            deliver();
        }
        function deliver() {
            busy(true, T.sending); tell('');
            var data = new FormData(form);
            if (data['delete'] && input) { data['delete'](input.name); }
            post(form.getAttribute('action'), data, function (status, body) {
                if (status === 200 && body && body.url) { clear(); location.replace(body.url); return; }
                busy(false);
                if (!body || status >= 500) { tell(status === 0 ? T.offline : T.failed); return; }
                if (body.stamp) { stamp.value = body.stamp; }
                if (body.files) { each(jobs.slice(), function (j) { if (j.state === 'ok' && body.files.indexOf(j.key) < 0) { drops(j); } }); }
                save();
                if (body.errors && show(body.errors)) { return; }
                tell(body.notice || body.error || T.failed);
                var way = body.moved ? [T.refresh, location.pathname] : body.ways && body.ways.whatsapp ? [T.write, body.ways.whatsapp] : null;
                if (way) { var a = make('a', '', way[0]); a.href = way[1]; say.appendChild(document.createTextNode(' ')); say.appendChild(a); }
            });
        }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (sending) { return; }
            if (show(missing())) { return; }
            wanted = true; tell('');
            if (pending()) { busy(true, T.waiting); } else { go(); }
        });
        /** Lo que ya se corrigió deja de estar marcado mientras se escribe. */
        function fixed(e) {
            var el = e.target, id = el.name === 'kind' ? 'kind-error' : el.id + '-error';
            save();
            if (el === input || String(el.value).replace(/\s/g, '') === '') { return; }
            each([[el.type === 'radio' ? null : el, id]].concat(el.id === 'phone' ? [[byId('email'), 'email-error']] : []), function (x) { if (byId(x[1]) && byId(x[1]).textContent) { mark(x[0], x[1], ''); tell(''); } });
        }
        form.addEventListener('input', fixed);
        form.addEventListener('change', fixed);
        window.addEventListener('pageshow', function (e) { if (e.persisted && !pending()) { busy(false); } });
        restore();
    }
    if (document.documentElement.className === 'js' && [].forEach && window.XMLHttpRequest) { each(document.querySelectorAll('[data-case-form]'), enhance); }

    /* --- Copiar el enlace e imprimir --- */
    each(document.querySelectorAll('[data-copy]'), function (el) {
        var text = el.querySelector('[data-label]'), before = text.textContent;
        function copied() { text.textContent = el.getAttribute('data-done'); setTimeout(function () { text.textContent = before; }, 3000); }
        function old() {
            var area = make('textarea'); area.value = el.getAttribute('data-copy'); area.setAttribute('readonly', ''); area.style.position = 'fixed'; area.style.opacity = '0';
            document.body.appendChild(area); area.select();
            try { if (document.execCommand('copy')) { copied(); } } catch (e) { /* queda escrito en la página */ }
            document.body.removeChild(area); el.focus();
        }
        el.addEventListener('click', function () { if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(el.getAttribute('data-copy')).then(copied, old); } else { old(); } });
    });
    each(document.querySelectorAll('[data-print]'), function (el) { el.addEventListener('click', function () { window.print(); }); });
})();
</script>
