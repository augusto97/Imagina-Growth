@extends('reviews.layout')
@section('title', __('Tu opinión'))
@section('head')
    <style>
        .products { display: grid; gap: 8px; margin: 0 0 6px; }
        .product { display: flex; align-items: center; gap: 12px; padding: 10px; border: 1px solid var(--line); border-radius: 12px; cursor: pointer; }
        .product img, .product .ph { width: 48px; height: 48px; border-radius: 8px; object-fit: cover; background: var(--soft); flex: none; }
        .product .ph { display: flex; align-items: center; justify-content: center; color: var(--muted); }
        .product .ph svg { width: 22px; height: 22px; }
        .product input { width: 20px; height: 20px; accent-color: var(--accent); flex: none; }
        .product.done { background: var(--soft); cursor: default; }
        .product.done img { opacity: .6; }
        .product.one { cursor: default; margin: 10px 0 12px; }
        .product:has(input:checked) { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); }
        fieldset { border: 0; padding: 0; margin: 0; min-width: 0; }
        legend { font-weight: 600; font-size: 14px; margin: 16px 0 6px; padding: 0; }
        /* 0.84.0: de 1 a 5 también en el código, para que las flechas del teclado suban y bajen como se espera; `data-n` pinta las elegidas. */
        .stars { display: flex; gap: 4px; width: max-content; max-width: 100%; border-radius: 10px; }
        .stars input { position: absolute; opacity: 0; width: 1px; height: 1px; }
        .stars label { font-size: 44px; line-height: 1; color: var(--star-off); cursor: pointer; padding: 2px; user-select: none; -webkit-tap-highlight-color: transparent; }
        .stars input:checked + label, .stars label:hover, .stars[data-n="1"] label:nth-of-type(-n+1), .stars[data-n="2"] label:nth-of-type(-n+2), .stars[data-n="3"] label:nth-of-type(-n+3), .stars[data-n="4"] label:nth-of-type(-n+4), .stars[data-n="5"] label { color: var(--star); }
        .stars label:has(~ label:hover) { color: var(--star); }
        .stars.bad { outline: 2px solid var(--err); outline-offset: 4px; }
        .stars input:focus-visible + label { outline: 3px solid var(--accent); border-radius: 6px; }
        .stars-hint { min-height: 20px; color: var(--muted); font-size: 14px; }
        /* 0.59.0: una zona para tocar con su ícono, sin el botón nativo del navegador (que sale en inglés). */
        .drop { position: relative; display: flex; flex-direction: column; align-items: center; gap: 2px; border: 1.5px dashed var(--line); border-radius: 14px; padding: 18px 14px; text-align: center; color: var(--muted); font-size: 14px; cursor: pointer; background: var(--soft); transition: border-color .15s; }
        .drop:hover, .drop:focus-within { border-color: var(--accent); }
        .drop:has(input:focus-visible) { outline: 3px solid var(--accent); outline-offset: 2px; }
        .drop svg { width: 26px; height: 26px; color: var(--accent); margin-bottom: 4px; }
        .drop strong { color: var(--fg); font-size: 15px; font-weight: 600; }
        .drop input { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
        .previews { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .previews figure { margin: 0; width: 72px; height: 72px; border-radius: 10px; overflow: hidden; background: var(--soft); display: flex; align-items: center; justify-content: center; font-size: 12px; color: var(--muted); }
        .previews img { width: 100%; height: 100%; object-fit: cover; }
        .reward { background: var(--soft); border-radius: 10px; padding: 10px 12px; font-size: 14px; margin: 14px 0 0; }
        .actions { margin-top: 20px; }
        .actions .error:not(:empty) { margin: 0 0 10px; }
        .error:empty { display: none; }
    </style>
@endsection
@section('content')
    @if (! empty($open))
        {{-- «Escribir reseña» desde la ficha (0.34.0, W10): sin pedido, sin puntos y siempre pasa por la revisión de la tienda. --}}
        <h1>{{ __('Escribe tu reseña') }}</h1>
        @php($one = $products[$selected] ?? null)
        @if ($one)
            <div class="product one">
                @if ($one['image'])
                    <img src="{{ $one['image'] }}" alt="" loading="lazy" referrerpolicy="no-referrer">
                @else
                    <span class="ph" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8h12l1 12H5L6 8z"/><path d="M9 10V6.5a3 3 0 0 1 6 0V10"/></svg></span>
                @endif
                <span>{{ $one['name'] }}</span>
            </div>
        @endif
        <p class="muted">{{ __('Tu opinión ayuda a otras personas a decidir. La tienda la revisa antes de publicarla.') }}</p>
    @else
        <h1>{{ $firstName !== '' ? __('¿Qué te pareció tu compra, :name?', ['name' => $firstName]) : __('¿Qué te pareció tu compra?') }}</h1>
        <p class="muted">{{ __('Te toma un minuto y ayuda a otras personas a decidir.') }}</p>
    @endif

    @if (count($errors) > 0)
        <div class="alert" role="alert">{{ __('Revisa los campos marcados.') }}</div>
    @endif

    <form method="post" action="{{ $action }}" enctype="multipart/form-data" id="review-form" novalidate>
        @if (! empty($open))
            <input type="hidden" name="t" value="{{ $stamp }}">
            {{-- Trampa para robots: una persona no ve este campo y lo deja vacío. --}}
            <div class="sr" aria-hidden="true"><label for="website">{{ __('No llenes este campo') }}</label><input type="text" id="website" name="website" tabindex="-1" autocomplete="off"></div>
        @endif
        @if (count($products) > 1)
            <fieldset>
                <legend>{{ __('¿Qué quieres calificar?') }}</legend>
                <div class="products">
                    @foreach ($products as $p)
                        <label class="product {{ $p['reviewed'] ? 'done' : '' }}">
                            <input type="radio" name="product" value="{{ $p['id'] }}" @checked((string) $selected === $p['id']) @disabled($p['reviewed'])>
                            @if ($p['image'])
                                <img src="{{ $p['image'] }}" alt="" loading="lazy" referrerpolicy="no-referrer">
                            @else
                                <span class="ph" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8h12l1 12H5L6 8z"/><path d="M9 10V6.5a3 3 0 0 1 6 0V10"/></svg></span>
                            @endif
                            <span>
                                {{ $p['name'] }}
                                @if ($p['reviewed'])
                                    <br><span class="ok small">✓ {{ __('Ya la calificaste') }}</span>
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>
                @if (isset($errors['product']))<p class="error">{{ $errors['product'] }}</p>@endif
            </fieldset>
        @else
            <input type="hidden" name="product" value="{{ $selected }}">
        @endif

        <fieldset>
            <legend id="rating-label">{{ __('Tu calificación') }}</legend>
            @php($picked = (int) ($old['rating'] ?? $rating))
            <div class="stars{{ isset($errors['rating']) ? ' bad' : '' }}" id="stars" role="radiogroup" aria-labelledby="rating-label" aria-describedby="rating-error" data-n="{{ $picked }}">
                @for ($i = 1; $i <= 5; $i++)
                    <input type="radio" id="star-{{ $i }}" name="rating" value="{{ $i }}" @checked($picked === $i) required>
                    <label for="star-{{ $i }}" title="{{ trans_choice(':count estrella|:count estrellas', $i) }}"><span aria-hidden="true">★</span><span class="sr">{{ trans_choice(':count estrella|:count estrellas', $i) }}</span></label>
                @endfor
            </div>
            <div class="stars-hint" id="stars-hint" aria-live="polite"></div>
            <p class="error" id="rating-error">{{ $errors['rating'] ?? '' }}</p>
        </fieldset>

        <label class="field" for="title">{{ __('Título (opcional)') }}</label>
        <input type="text" id="title" name="title" maxlength="120" value="{{ $old['title'] ?? '' }}" placeholder="{{ __('Ej.: Excelente atención') }}">
        @if (isset($errors['title']))<p class="error">{{ $errors['title'] }}</p>@endif

        <label class="field" for="body">{{ __('Cuéntanos más (opcional)') }}</label>
        <textarea id="body" name="body" maxlength="3000" placeholder="{{ __('¿Qué te gustó? ¿Cómo lo usaste?') }}">{{ $old['body'] ?? '' }}</textarea>
        @if (isset($errors['body']))<p class="error">{{ $errors['body'] }}</p>@endif

        <label class="field" for="media">{{ $photos ? __('Fotos o video (opcional)') : __('Video (opcional)') }}</label>
        <label class="drop">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg>
            <strong id="drop-title">{{ $photos ? __('Agregar fotos o video') : __('Agregar un video') }}</strong>
            <span>{{ $photos ? __('Hasta :n archivos. Un video de hasta :mb.', ['n' => $maxFiles, 'mb' => $videoMb."\u{00A0}MB"]) : __('Un video de hasta :mb.', ['mb' => $videoMb."\u{00A0}MB"]) }}</span>
            <input type="file" id="media" name="media[]" multiple accept="{{ $photos ? 'image/jpeg,image/png,image/webp,video/mp4,video/quicktime' : 'video/mp4,video/quicktime' }}" data-max="{{ $maxFiles }}" data-video="{{ $videoMb }}" data-image="{{ $imageMb }}" data-total="{{ $totalMb }}" aria-describedby="media-error">
        </label>
        <div class="previews" id="previews" aria-live="polite"></div>
        <p class="error" id="media-error" role="alert">{{ $errors['media'] ?? '' }}</p>
        @foreach ($errors as $k => $e)
            @if (str_starts_with((string) $k, 'media.'))<p class="error">{{ $e }}</p>@endif
        @endforeach

        @if (($rewards['review'] ?? 0) > 0 || ($rewards['media'] ?? 0) > 0)
            <p class="reward">
                {{ __('Te damos :points puntos por tu reseña', ['points' => $rewards['review']]) }}@if (($rewards['media'] ?? 0) > 0){{ __(' y :points más si subes una foto o video', ['points' => $rewards['media']]) }}@endif.
            </p>
        @endif

        <label class="field" for="author_name">{{ __('Así aparecerá tu nombre') }}</label>
        <input type="text" id="author_name" name="author_name" maxlength="40" required value="{{ $author }}" autocomplete="off" aria-describedby="author-error">
        <p class="error" id="author-error">{{ $errors['author_name'] ?? '' }}</p>
        <p class="muted small" style="margin-top:8px">{{ __('Tu reseña puede publicarse en la tienda. No escribas datos personales como tu teléfono o tu dirección.') }}</p>

        <div class="actions">
            {{-- 0.84.0: en un celular las estrellas quedan arriba, fuera de la vista; lo que falta se dice también aquí. --}}
            <p class="error" id="form-error" role="alert"></p>
            <button type="submit" class="block" id="submit">{{ __('Enviar mi reseña') }}</button>
        </div>
    </form>
@endsection
@section('scripts')
<script>
(function () {
    var form = document.getElementById('review-form'), stars = document.getElementById('stars'), hint = document.getElementById('stars-hint');
    var labels = {1: @json(__('Muy malo')), 2: @json(__('Malo')), 3: @json(__('Regular')), 4: @json(__('Bueno')), 5: @json(__('Excelente'))};
    function el(id) { return document.getElementById(id); }
    function say(id, message) { var p = el(id); if (p) { p.textContent = message; } }
    function rating() { return document.querySelector('input[name=rating]:checked'); }
    function showRating() {
        var c = rating();
        hint.textContent = c ? labels[c.value] : '';
        stars.setAttribute('data-n', c ? c.value : '0');
        if (c) { stars.classList.remove('bad'); say('rating-error', ''); say('form-error', ''); }
    }

    // Lo escrito se guarda en esta pestaña hasta enviarlo: si la subida falla, al volver sigue ahí (0.84.0). La página de gracias lo borra.
    var draft = 'igr-review:' + form.getAttribute('action'), fields = ['title', 'body', 'author_name'];
    function save() {
        try {
            var c = rating(), out = {rating: c ? c.value : ''};
            fields.forEach(function (id) { out[id] = el(id).value; });
            sessionStorage.setItem(draft, JSON.stringify(out));
        } catch (e) { /* sin almacenamiento: no se guarda */ }
    }
    try {
        var old = JSON.parse(sessionStorage.getItem(draft) || 'null');
        if (old && !el('title').value && !el('body').value) {
            fields.forEach(function (id) { if (old[id]) { el(id).value = old[id]; } });
            var star = !rating() && old.rating && el('star-' + old.rating);
            if (star) { star.checked = true; }
        }
    } catch (e) { /* sin almacenamiento */ }
    form.addEventListener('input', save);
    form.addEventListener('change', save);
    document.querySelectorAll('input[name=rating]').forEach(function (i) { i.addEventListener('change', showRating); });
    if (rating()) { showRating(); }

    // Fotos: se reducen en el navegador (máx. 1600 px, JPEG) para subir rápido con datos móviles.
    // El servidor las vuelve a procesar y les quita los metadatos de todas formas.
    var input = el('media'), previews = el('previews'), MB = 1048576, busy = false;
    function limit(name, fallback) { return parseFloat(input.getAttribute('data-' + name)) || fallback; }
    var max = limit('max', 5), videoMb = limit('video', 20), imageMb = limit('image', 10), totalMb = limit('total', videoMb);
    function size(bytes) {
        var mb = bytes / MB;
        return (mb >= 25 ? Math.round(mb) : Math.round(mb * 10) / 10).toLocaleString('es-CO');
    }
    function put(text, values) { for (var k in values) { text = text.replace(':' + k, String(values[k])); } return text; }
    function isImage(f) { return /^image\//.test(f.type); }
    function shrink(file) {
        return new Promise(function (resolve) {
            if (!/^image\/(jpeg|png|webp)$/.test(file.type) || !window.createImageBitmap) { resolve(file); return; }
            createImageBitmap(file).then(function (bmp) {
                var scale = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
                var canvas = document.createElement('canvas');
                canvas.width = Math.round(bmp.width * scale); canvas.height = Math.round(bmp.height * scale);
                var ctx = canvas.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(function (blob) { resolve(blob ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', {type: 'image/jpeg'}) : file); }, 'image/jpeg', 0.85);
            }).catch(function () { resolve(file); });
        });
    }
    var dropTitle = el('drop-title'), dropEmpty = dropTitle.textContent;
    var chosen = {one: @json(__('1 archivo listo · Cambiar')), other: @json(__(':n archivos listos · Cambiar'))};
    function show(files) {
        dropTitle.textContent = files.length === 0 ? dropEmpty : files.length === 1 ? chosen.one : put(chosen.other, {n: files.length});
        previews.innerHTML = '';
        files.forEach(function (f) {
            var fig = document.createElement('figure');
            if (isImage(f)) { var img = document.createElement('img'); img.alt = ''; img.src = URL.createObjectURL(f); fig.appendChild(img); }
            else { fig.textContent = '▶ ' + @json(__('Video')); }
            previews.appendChild(fig);
        });
    }
    /** Deja en el campo solo lo que se puede subir. Un navegador viejo no permite quitar uno: ahí se vacía y se elige otra vez. */
    function keep(files, all) {
        if (window.DataTransfer) { var dt = new DataTransfer(); files.forEach(function (f) { dt.items.add(f); }); input.files = dt.files; return files; }
        if (files.length === all.length) { return files; }
        input.value = '';
        return [];
    }
    // El peso se revisa al elegir el archivo (0.84.0): antes la persona esperaba toda la subida para perderlo todo.
    input.addEventListener('change', function () {
        var all = Array.prototype.slice.call(input.files), files = [], videos = 0, problem = '';
        all.forEach(function (f) {
            if (!isImage(f) && f.size > videoMb * MB) { problem = put(@json(__('Ese video pesa :size MB; el máximo son :max MB. Elige uno más corto o envía tu reseña sin él.')), {size: size(f.size), max: videoMb}); return; }
            if (!isImage(f) && ++videos > 1) { problem = problem || @json(__('Solo puedes subir un video.')); return; }
            if (files.length >= max) { problem = problem || put(put(@json(__('Puedes subir hasta :n archivos: dejamos los primeros :n.')), {n: max}), {n: max}); return; }
            files.push(f);
        });
        say('media-error', problem);
        files = keep(files, all);
        show(files);
        if (files.length === 0) { return; }
        busy = true;
        Promise.all(files.map(shrink)).then(function (out) {
            var light = out.filter(function (f) { return !isImage(f) || f.size <= imageMb * MB; });
            if (light.length < out.length) { say('media-error', put(@json(__('Esa foto pesa más de :max MB. Elige otra más liviana.')), {max: imageMb})); }
            var weight = light.reduce(function (sum, f) { return sum + f.size; }, 0);
            if (weight > totalMb * MB) {
                say('media-error', put(@json(__('El video y las fotos pesan :size MB juntos; el máximo son :max MB. Elige un video más corto o menos fotos.')), {size: size(weight), max: Math.floor(totalMb)}));
                light = light.filter(isImage);
            }
            light = keep(light, files);
            if (light.length !== files.length) { show(light); }
            busy = false;
        }).catch(function () { busy = false; });
    });

    /** Lleva la pantalla y el foco a lo que falta, y lo dice ahí y junto al botón (0.84.0). */
    function missing(field, error, message) {
        say(error, message);
        say('form-error', message);
        var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        field.scrollIntoView({block: 'center', behavior: calm ? 'auto' : 'smooth'});
        (field === stars ? el('star-1') : field).focus({preventScroll: true});
    }
    form.addEventListener('submit', function (e) {
        if (busy) { e.preventDefault(); setTimeout(function () { form.requestSubmit ? form.requestSubmit() : form.submit(); }, 300); return; }
        if (!rating()) { e.preventDefault(); stars.classList.add('bad'); missing(stars, 'rating-error', @json(__('Elige de 1 a 5 estrellas.'))); return; }
        if (el('author_name').value.trim().length < 2) { e.preventDefault(); missing(el('author_name'), 'author-error', @json(__('Escribe tu nombre, como quieres que aparezca.'))); return; }
        save();
        var btn = el('submit'); btn.disabled = true; btn.textContent = @json(__('Enviando…'));
    });
    el('author_name').addEventListener('input', function () { say('author-error', ''); say('form-error', ''); });
    // Al volver con el botón «Atrás», la página puede salir como quedó: el botón se vuelve a encender.
    window.addEventListener('pageshow', function (e) { if (e.persisted) { var btn = el('submit'); btn.disabled = false; btn.textContent = @json(__('Enviar mi reseña')); } });
})();
</script>
@endsection
