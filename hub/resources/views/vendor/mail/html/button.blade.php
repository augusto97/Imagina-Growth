@props([
    'url',
    'color' => 'primary',
    'align' => 'center',
])
@aware(['brand' => null])
@php($fill = $color === 'primary' ? \App\Domain\Platform\Branding\MailBrand::for($brand)->color : null)
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
<a href="{{ $url }}" class="button button-{{ $color }}"@if ($fill) style="background-color: {{ $fill }}; border-color: {{ $fill }}; border-radius: 8px; font-weight: 600;"@endif target="_blank" rel="noopener">{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
