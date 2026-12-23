@extends('documents.layout')

@section('body')
    @php($cv = $content['cv'])
    @include('documents.contact')

    <h2>{{ $text('section.summary') }}</h2>
    <p>{{ implode(' ', array_column($cv['summary'], 'text')) }}</p>

    @foreach (['experiences' => ['role', 'employer'], 'projects' => ['name', null], 'education' => ['qualification', 'institution']] as $section => [$name, $place])
        @foreach ($cv[$section] as $entry)
            {{-- An entry stays on one page. One too long for that keeps its title with its first line. --}}
            @php($whole = mb_strlen(implode(array_column($entry['lines'], 'text'))) <= 1200)
            @php($first = $whole ? $entry['lines'] : array_slice($entry['lines'], 0, 1))
            <div @class(['together', 'next' => ! $loop->first])>
                @if ($loop->first)
                    <h2>{{ $text("section.{$section}") }}</h2>
                @endif
                <h3>{{ $entry[$name] }}</h3>
                <p class="muted">{{ implode(' · ', $details([$place === null ? null : $entry[$place], $entry['location'] ?? null, $period($entry)])) }}</p>
                @isset($entry['url'])
                    <p class="muted"><a href="{{ $entry['url'] }}">{{ $entry['url'] }}</a></p>
                @endisset
                @if ($first !== [])
                    <ul>
                        @foreach ($first as $line)
                            <li>{{ $line['text'] }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
            @if (! $whole && count($entry['lines']) > 1)
                <ul>
                    @foreach (array_slice($entry['lines'], 1) as $line)
                        <li>{{ $line['text'] }}</li>
                    @endforeach
                </ul>
            @endif
        @endforeach
    @endforeach

    @if ($cv['skills'] !== [])
        <div class="together">
            <h2>{{ $text('section.skills') }}</h2>
            <p>{{ implode(', ', array_column($cv['skills'], 'name')) }}</p>
        </div>
    @endif

    @if ($cv['languages'] !== [])
        <div class="together">
            <h2>{{ $text('section.languages') }}</h2>
            @foreach ($cv['languages'] as $language)
                <p>{{ $language['name'] }} ({{ $text("level.{$language['level']}") }})</p>
            @endforeach
        </div>
    @endif

    @foreach ($cv['certifications'] as $certification)
        <div class="together">
            @if ($loop->first)
                <h2>{{ $text('section.certifications') }}</h2>
            @endif
            <p>{{ implode(' · ', $details([
                $certification['name'],
                $certification['issuer'] ?? null,
                isset($certification['issued']) ? $month($certification['issued']) : null,
                isset($certification['expires']) ? str_replace(':date', $month($certification['expires']), $text('expires')) : null,
            ])) }}</p>
        </div>
    @endforeach
@endsection
