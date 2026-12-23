<h1>{{ $content['cv']['contact']['name'] }}</h1>
<div class="contact muted">
    <p>{{ implode(' · ', $contact) }}</p>
    @foreach ($content['cv']['links'] as $link)
        <p><a href="{{ $link['url'] }}">{{ $link['url'] }}</a></p>
    @endforeach
</div>
