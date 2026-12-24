<section class="card noprint" id="agregar">
    <div>
        <h2>{{ $needed ? __('Agrega lo que falta') : __('Agregar algo a tu caso') }}</h2>
        <p class="muted">{{ $needed ? __('Apenas llegue seguimos. La fecha para responderte no cambia.') : __('Otro dato, una foto o un documento. Lo ve quien lleva tu caso.') }}</p>
    </div>
    @if ($needed && $asked)
        <div class="answer">
            <p class="muted small">{{ __('Te escribimos el :when', ['when' => $asked['when']]) }}</p>
            <p class="text">{{ $asked['text'] }}</p>
        </div>
    @endif
    @include('cases._write', ['action' => 'agregar', 'ask' => $needed ? __('¿Qué quieres decirnos?') : __('¿Qué quieres agregar?'), 'need' => __('Escribe algo o sube un archivo.'), 'button' => __('Enviar')])
</section>
