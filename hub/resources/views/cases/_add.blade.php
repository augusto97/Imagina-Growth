<section class="card noprint" id="agregar">
    <div>
        <h2>{{ $needed ? __('Agrega lo que falta') : __('Agregar algo a tu caso') }}</h2>
        <p class="muted">{{ $needed ? __('Con esto seguimos. La fecha para responderte no cambia.') : __('Otro dato, una foto o un documento. Lo ve quien lleva tu caso.') }}</p>
    </div>
    @include('cases._write', ['action' => 'agregar', 'ask' => __('¿Qué quieres agregar?'), 'need' => __('Escribe algo o sube un archivo.'), 'button' => __('Agregar')])
</section>
