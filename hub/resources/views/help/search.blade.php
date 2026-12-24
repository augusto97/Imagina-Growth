@extends('help.layout')
@section('title', __('Resultados de «:q»', ['q' => $page->query]).' · '.$title)
@section('content')
    <div class="hero small"><div class="wrap">@include('help._search')</div></div>
    <main id="contenido" class="wrap" tabindex="-1">
        <nav class="crumbs" aria-label="{{ __('Dónde estás') }}"><a href="{{ $page->url('', [], false) }}">@include('help._icon', ['name' => 'left']){{ __('Toda la ayuda') }}</a></nav>
        @if ($rows === [])
            <h1 class="title">{{ __('No encontramos nada sobre «:q»', ['q' => $page->query]) }}</h1>
            @include('help._ways', ['heading' => __('Pregúntanos directamente')])
            @if ($topics !== [])
                <section aria-labelledby="temas">
                    <h2 class="sub" id="temas">{{ __('O mira por tema') }}</h2>
                    <div class="card">
                        <ul class="list first">
                            @foreach ($topics as $topic)
                                <li><a href="{{ $page->url('/tema/'.$topic['key'], [], false) }}"><span class="t">{{ $topic['name'] }}</span>@include('help._icon', ['name' => 'right'])</a></li>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif
        @else
            <h1 class="title">{{ count($rows) === 1 ? __('Una respuesta para «:q»', ['q' => $page->query]) : __(':n respuestas para «:q»', ['n' => count($rows), 'q' => $page->query]) }}</h1>
            <div class="card">
                <ul class="list rich first">
                    @foreach ($rows as $row)
                        <li><a href="{{ $page->url('/'.$row['slug']) }}"><span><span class="t">{{ $row['title'] }}</span><span class="l">{{ $row['lead'] }}</span></span>@include('help._icon', ['name' => 'right'])</a></li>
                    @endforeach
                </ul>
            </div>
            @include('help._ways')
        @endif
    </main>
@endsection
