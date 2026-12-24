{{-- El mensaje y los datos de una campaña (0.94.0): lo que se aprueba, y después lo que quedó guardado de esa respuesta. --}}
@foreach ($row['versions'] as $version)
    @if ($version['message'])
        <figure class="seen">
            <figcaption class="small muted">
                @if (count($row['versions']) > 1)<b class="ver">{{ __('Versión :key', ['key' => $version['key']]) }}</b>@endif
                {{ __('Así llega :by, con los datos de una persona de ejemplo', ['by' => $row['by']]) }}
            </figcaption>
            @include('approvals._message', ['message' => $version['message'], 'src' => $self.'/correo/'.$row['id'].'/'.$version['key']])
        </figure>
    @endif
@endforeach
<dl class="facts">
    @foreach ($row['facts'] as $fact)
        <div>
            <dt>{{ $fact['label'] }}</dt>
            <dd><b>{{ $fact['value'] }}</b>@foreach ($fact['notes'] as $note)<span>{{ $note }}</span>@endforeach</dd>
        </div>
    @endforeach
</dl>
