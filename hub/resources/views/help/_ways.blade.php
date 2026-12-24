{{-- Por dónde seguir: siempre al final, con lo que la persona buscaba ya escrito. --}}
@if ($ways !== [] || $contact)
    <section class="card ways" aria-labelledby="escribenos">
        <h2 class="sub" id="escribenos">{{ $heading ?? __('¿No encontraste lo que buscabas?') }}</h2>
        @if ($ways !== [])
            <p>{{ __('Escríbenos y te ayudamos.') }}</p>
            <div class="row">
                @foreach ($ways as $way)
                    <a class="btn {{ $way['key'] === 'whatsapp' ? 'wa' : 'plain' }}" href="{{ $way['url'] }}"@if ($page->preview) target="_blank"@endif rel="noopener">@include('help._icon', ['name' => $way['key']]){{ $way['label'] }}</a>
                @endforeach
            </div>
        @else
            <p>{{ __('Escríbenos: :contact', ['contact' => $contact]) }}</p>
        @endif
    </section>
@endif
