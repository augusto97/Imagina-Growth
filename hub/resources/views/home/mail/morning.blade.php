<x-mail::message :brand="$brand ?? null">
# {{ $notice->greeting }}

@foreach ($alerts as $alert)
**{{ $alert['title'] }}.** {{ $alert['body'] }}@if ($alert['url'] !== null){{ $br }}[{{ __('home.daily.mail.fix') }}]({{ $alert['url'] }})@endif


@endforeach
@if ($notice->happened !== '')
{{ $notice->happened }}

@endif
@if ($notice->waiting > 0)
{{ $notice->waitingText() }}{{ $br }}[{{ __('home.daily.mail.chats') }}]({{ $inbox }})

@endif
@if ($points !== [])
## {{ __('home.daily.mail.today') }}

@foreach ($points as $point)
**{{ $point['title'] }}**{{ $br }}{{ $point['why'] }}

<x-mail::button :url="$point['url']" align="left">
{{ $point['action'] }}
</x-mail::button>

@endforeach
@endif
@if ($notice->others > 0)
{{ $notice->othersText() }}{{ $br }}[{{ __('home.daily.mail.see') }}]({{ $home }})

@elseif ($points === [])
[{{ __('home.daily.mail.see') }}]({{ $home }})

@endif
<x-slot:subcopy>
{{ __('home.daily.mail.foot', ['hour' => $at, 'workspace' => $workspaceName]) }}{{ $br }}[{{ __('home.daily.mail.settings') }}]({{ $settings }})
</x-slot:subcopy>
</x-mail::message>
