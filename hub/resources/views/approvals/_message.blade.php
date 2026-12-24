{{-- Un mensaje como le llega a la gente (0.94.0). `$message` sale de la copia que se guardó al pedirla (`Facts\MessagePreview`). --}}
@php
    $web = fn ($value) => is_string($value) && preg_match('#^https?://#i', $value) === 1 ? $value : null;
@endphp
@if ($message['kind'] === 'whatsapp')
    @php $media = $web($message['header']['value'] ?? null); @endphp
    <div class="wa">
        <div class="bubble">
            @switch($message['header']['type'] ?? null)
                @case('image')
                    @if ($media)<img src="{{ $media }}" alt="{{ __('Imagen del mensaje') }}" referrerpolicy="no-referrer">@else<p class="media">{{ __('Aquí va una imagen') }}</p>@endif
                    @break
                @case('video')
                    @if ($media)<video src="{{ $media }}" controls preload="metadata" playsinline aria-label="{{ __('Video del mensaje') }}"></video>@else<p class="media">{{ __('Aquí va un video') }}</p>@endif
                    @break
                @case('document')
                    @if ($media)<a class="media" href="{{ $media }}" target="_blank" rel="noopener noreferrer nofollow">@include('cases._icon', ['i' => 'clip']){{ __('Abrir el archivo') }}</a>@else<p class="media">{{ __('Aquí va un archivo') }}</p>@endif
                    @break
                @case('location')
                    <p class="media">{{ __('Aquí va una ubicación') }}</p>
                    @break
                @case('text')
                    <p class="wa-head">{{ $message['header']['value'] }}</p>
            @endswitch
            <p class="wa-text">{{ \App\Domain\Approvals\Support\WhatsAppHtml::of($message['text']) }}</p>
            @if ($message['footer'])
                <p class="wa-foot">{{ $message['footer'] }}</p>
            @endif
        </div>
        @if ($message['buttons'] !== [])
            <ul class="wa-btns" aria-label="{{ __('Botones del mensaje') }}">
                @foreach ($message['buttons'] as $button)
                    @php $to = $button['type'] === 'URL' ? $web($button['to']) : null; @endphp
                    <li>
                        @if ($to)<a href="{{ $to }}" target="_blank" rel="noopener noreferrer nofollow">{{ $button['text'] }}</a>
                        @else<span>{{ $button['type'] === 'COPY_CODE' && $button['to'] ? __('Copiar el código :code', ['code' => $button['to']]) : $button['text'] }}</span>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
    @foreach ($message['buttons'] as $button)
        @if ($button['type'] === 'URL' && $web($button['to']))
            <p class="small muted goes">{{ __('El botón «:text» lleva a :url', ['text' => $button['text'], 'url' => preg_replace('#^https?://(www\.)?#i', '', $button['to'])]) }}</p>
        @elseif ($button['type'] === 'PHONE_NUMBER' && $button['to'])
            <p class="small muted goes">{{ __('El botón «:text» llama al :phone', ['text' => $button['text'], 'phone' => $button['to']]) }}</p>
        @endif
    @endforeach
    @if ($message['asks_to_call'] ?? false)
        <p class="small muted goes">{{ __('También les pide permiso para llamarlas por WhatsApp.') }}</p>
    @endif
@elseif ($message['kind'] === 'email')
    <div class="mail">
        <p class="mail-head"><span class="sr">{{ __('Asunto:') }}</span> <b>{{ $message['subject'] }}</b>@if ($message['preheader'])<span class="muted small">{{ $message['preheader'] }}</span>@endif</p>
        <iframe src="{{ $src }}" title="{{ __('El correo completo') }}" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" loading="lazy" data-mail></iframe>
    </div>
    <p class="mail-more">
        <button type="button" class="link onlyjs" data-more data-less="{{ __('Ver menos') }}" aria-expanded="false" hidden>{{ __('Ver todo el correo') }}</button>
        <a class="link nojs" href="{{ $src }}" target="_blank" rel="noopener">{{ __('Abrir el correo completo') }}</a>
    </p>
@else
    <div class="sms"><p class="bubble">{{ $message['text'] }}</p></div>
    @if (($message['segments'] ?? 1) > 1)
        <p class="small muted goes">{{ __('Es largo: cuenta como :count mensajes por persona.', ['count' => $message['segments']]) }}</p>
    @endif
@endif
