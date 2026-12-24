@extends('help.layout')
@section('title', $answer['title'].' · '.$business)
@section('summary', $summary)
@if ($indexable && $answer['kind'] === 'faq')
    @section('head')
        {{-- Los datos que Google pide para una pregunta frecuente. No es un programa: el navegador no lo ejecuta. --}}
        <script type="application/ld+json">{!! json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => [['@type' => 'Question', 'name' => $answer['title'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer['plain']]]]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    @endsection
@endif
@section('content')
    <div class="hero small thin"><div class="wrap">@include('help._search')</div></div>
    <main id="contenido" class="wrap" tabindex="-1">
        <div class="answer">
            <nav class="crumbs" aria-label="{{ __('Dónde estás') }}">
                @if ($page->query !== '')
                    <a href="{{ $page->url() }}">@include('help._icon', ['name' => 'left']){{ __('Volver a los resultados') }}</a>
                @else
                    <a href="{{ $page->url('', [], false) }}">{{ __('Toda la ayuda') }}</a>@include('help._icon', ['name' => 'right'])<a href="{{ $page->url('/tema/'.$topic['key'], [], false) }}">{{ $topic['name'] }}</a>
                @endif
            </nav>
            <h1 class="title">{{ $answer['title'] }}</h1>
            <div class="card">
                @if ($answer['toc'] !== [])
                    <nav class="toc" aria-label="{{ __('En esta respuesta') }}">
                        <strong aria-hidden="true">{{ __('En esta respuesta') }}</strong>
                        <ul>
                            @foreach ($answer['toc'] as $part)
                                <li class="{{ $part['level'] > 2 ? 'in' : '' }}"><a href="#{{ $part['id'] }}">{{ $part['text'] }}</a></li>
                            @endforeach
                        </ul>
                    </nav>
                @endif
                {{-- HelpMarkdown escapa todo lo que no es suyo: es el único HTML que sale sin pasar por aquí. --}}
                <article>{!! $answer['html'] !!}</article>
                <div class="useful" id="te-sirvio" tabindex="-1">
                    @if ($said === 'si')
                        <p class="thanks" role="status">@include('help._icon', ['name' => 'check']){{ __('¡Qué bueno! Gracias por decirnos.') }}</p>
                    @elseif ($said === 'gracias')
                        <p class="thanks" role="status">@include('help._icon', ['name' => 'check']){{ __('Gracias. Lo vamos a tener en cuenta.') }}</p>
                    @elseif ($said === 'no')
                        <h2 role="status">{{ __('Gracias por decirnos. ¿Qué te faltó?') }}</h2>
                        <form class="more" method="post" action="{{ $page->url('/'.$answer['slug'].'/sirvio') }}">
                            <label class="sr" for="falta">{{ __('Qué te faltó') }}</label>
                            <textarea id="falta" name="falta" maxlength="200" placeholder="{{ __('Cuéntanos qué querías saber') }}">{{ $page->query }}</textarea>
                            <div class="hp" aria-hidden="true"><label>{{ __('Deja esto vacío') }}<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                            <button class="btn plain" type="submit">{{ __('Enviar') }}</button>
                        </form>
                    @else
                        <form class="ask" method="post" action="{{ $page->url('/'.$answer['slug'].'/sirvio') }}">
                            <h2>{{ __('¿Te sirvió esta respuesta?') }}</h2>
                            <div class="hp" aria-hidden="true"><label>{{ __('Deja esto vacío') }}<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                            <div class="two">
                                <button class="btn plain" type="submit" name="r" value="si">@include('help._icon', ['name' => 'up']){{ __('Sí') }}</button>
                                <button class="btn plain" type="submit" name="r" value="no">@include('help._icon', ['name' => 'down']){{ __('No') }}</button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
            @if ($said === 'no')
                @include('help._ways', ['heading' => __('Mejor pregúntanos')])
            @endif
            @if ($more !== [])
                <section class="more" aria-labelledby="mas">
                    <h2 class="sub" id="mas">{{ $topic['key'] === 'otras' ? $topic['name'] : __('Más sobre :topic', ['topic' => $topic['name']]) }}</h2>
                    <div class="card">
                        <ul class="list first">
                            @foreach ($more as $row)
                                <li><a href="{{ $page->url('/'.$row['slug'], [], false) }}"><span class="t">{{ $row['title'] }}</span>@include('help._icon', ['name' => 'right'])</a></li>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif
            @if ($said !== 'no')
                @include('help._ways')
            @endif
        </div>
    </main>
@endsection
