@props(['url', 'name', 'logo' => null])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if ($logo)
<img src="{{ $logo }}" alt="{{ $name }}" height="40" style="display: inline-block; height: 40px; width: auto; max-width: 240px; border: 0;">
@else
{{ $name }}
@endif
</a>
</td>
</tr>
