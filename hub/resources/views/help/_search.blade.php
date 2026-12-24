{{-- El buscador: un formulario de los de siempre, sin JavaScript. --}}
<form class="search" role="search" action="{{ $page->base }}" method="get">
    @if ($page->token() !== null)
        <input type="hidden" name="vista" value="{{ $page->token() }}">
    @endif
    <div class="box">
        <label class="sr" for="q">{{ __('Buscar en la ayuda') }}</label>
        @include('help._icon', ['name' => 'search'])
        <input id="q" type="search" name="q" value="{{ $page->query }}" maxlength="{{ \App\Domain\HelpPage\Support\HelpSearch::QUERY_MAX }}" placeholder="{{ __('Escribe tu pregunta') }}" autocomplete="off" enterkeyhint="search">
    </div>
    <button class="btn" type="submit">{{ __('Buscar') }}</button>
</form>
