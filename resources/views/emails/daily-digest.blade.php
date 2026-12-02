<x-mail::message>
# Morning Round-Up

{{ $date }}

@foreach ($sections as $section)
@if ($section['title'] !== '')
**{{ $section['title'] }}**

@endif
@foreach ($section['lines'] as $line)
{{ $line }}
@endforeach

@endforeach
<x-mail::button :url="$url">
Open the dashboard
</x-mail::button>

Written by {{ $writer }}. You get this because you manage a team on {{ config('app.name') }}.
</x-mail::message>
