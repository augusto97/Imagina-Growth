@extends('help.layout')
@section('title', $topic['name'].' · '.$title)
@section('content')
    <div class="hero small"><div class="wrap">@include('help._search')</div></div>
    <main id="contenido" class="wrap" tabindex="-1">
        <nav class="crumbs" aria-label="{{ __('Dónde estás') }}"><a href="{{ $page->url('', [], false) }}">@include('help._icon', ['name' => 'left']){{ __('Toda la ayuda') }}</a></nav>
        <h1 class="title">{{ $topic['name'] }}</h1>
        <div class="card">
            <ul class="list rich first">
                @foreach ($rows as $row)
                    <li><a href="{{ $page->url('/'.$row['slug'], [], false) }}"><span><span class="t">{{ $row['title'] }}</span><span class="l">{{ $row['lead'] }}</span></span>@include('help._icon', ['name' => 'right'])</a></li>
                @endforeach
            </ul>
        </div>
        @if ($pages > 1)
            <nav class="pages" aria-label="{{ __('Páginas') }}">
                @if ($at > 1)
                    <a class="btn plain" rel="prev" href="{{ $page->url('/tema/'.$topic['key'], $at > 2 ? ['pagina' => (string) ($at - 1)] : [], false) }}">@include('help._icon', ['name' => 'left']){{ __('Anteriores') }}</a>
                @else
                    <span></span>
                @endif
                <span>{{ __('Página :at de :pages', ['at' => $at, 'pages' => $pages]) }}</span>
                @if ($at < $pages)
                    <a class="btn plain" rel="next" href="{{ $page->url('/tema/'.$topic['key'], ['pagina' => (string) ($at + 1)], false) }}">{{ __('Siguientes') }}@include('help._icon', ['name' => 'right'])</a>
                @else
                    <span></span>
                @endif
            </nav>
        @endif
        @include('help._ways')
    </main>
@endsection
