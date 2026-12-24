{{-- Los correos de la plataforma con la marca que toca (MailBrand): `:brand="$brand ?? null"` en cada vista. --}}
@props(['brand' => null])
@php($mark = \App\Domain\Platform\Branding\MailBrand::for($brand))
<x-mail::layout :name="$mark->name">
<x-slot:header>
<x-mail::header :url="$mark->url" :name="$mark->name" :logo="$mark->logoUrl" />
</x-slot:header>

{!! $slot !!}

@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

<x-slot:footer>
<x-mail::footer>
{{ $mark->footer }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
