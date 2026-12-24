{{-- El enlace del caso: guardarlo, recibir las novedades por WhatsApp (`CaseClaim`) o imprimirlo. --}}
<section class="card noprint" id="enlace">
    <div>
        <h2>{{ __('Guarda este enlace') }}</h2>
        <p class="muted">{{ __('Aquí ves en qué va y la respuesta. No lo compartas: quien lo tenga puede ver tu caso.') }}</p>
    </div>
    <p class="url">{{ $url }}</p>
    @if ($wa)
        <div>
            <a class="btn" href="{{ $wa }}" target="_blank" rel="noopener noreferrer">@include('cases._icon', ['i' => 'chat']){{ __('Recibirlo por WhatsApp') }}</a>
            <p class="hint">{{ __('Se abre un mensaje ya escrito: envíalo y te contamos por ahí las novedades.') }}</p>
        </div>
    @endif
    <div class="btns">
        <button type="button" class="btn quiet onlyjs" data-copy="{{ $url }}" data-done="{{ __('Enlace copiado') }}">@include('cases._icon', ['i' => 'link'])<span data-label aria-live="polite">{{ __('Copiar enlace') }}</span></button>
        <button type="button" class="btn quiet onlyjs" data-print>@include('cases._icon', ['i' => 'print']){{ __('Imprimir') }}</button>
    </div>
</section>
