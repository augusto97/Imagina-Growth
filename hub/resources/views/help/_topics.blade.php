{{-- Los temas con sus respuestas. --}}
<div class="topics {{ count($topics) > 1 ? 'two' : '' }}">
    @foreach ($topics as $topic)
        <section class="card topic" aria-labelledby="tema-{{ $topic['key'] }}">
            <h2 id="tema-{{ $topic['key'] }}">{{ $topic['name'] }}</h2>
            <ul class="list">
                @foreach ($topic['rows'] as $row)
                    <li><a href="{{ $page->url('/'.$row['slug'], [], false) }}"><span class="t">{{ $row['title'] }}</span>@include('help._icon', ['name' => 'right'])</a></li>
                @endforeach
            </ul>
            @if ($topic['count'] > count($topic['rows']))
                <a class="all" href="{{ $page->url('/tema/'.$topic['key'], [], false) }}">{{ __('Ver las :n', ['n' => $number($topic['count'])]) }}<span class="sr"> {{ __('de :topic', ['topic' => $topic['name']]) }}</span>@include('help._icon', ['name' => 'right'])</a>
            @endif
        </section>
    @endforeach
</div>
