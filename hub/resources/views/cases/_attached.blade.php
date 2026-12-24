{{-- Los archivos que ya están en el caso: una foto se abre; un PDF se baja. --}}
@if ($files !== [])
    <ul class="attached">
        @foreach ($files as $file)
            <li><a href="{{ $self }}/archivo/{{ $file['id'] }}{{ $file['image'] ? '?ver=1' : '' }}" @if ($file['image']) target="_blank" rel="noopener" @endif>@include('cases._icon', ['i' => 'clip'])<span>{{ $file['name'] }}</span></a> <span class="muted small">{{ $file['size'] }}</span></li>
        @endforeach
    </ul>
@endif
