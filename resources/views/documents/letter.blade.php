@extends('documents.layout')

@section('body')
    <div class="letter">
        @include('documents.contact')
        <p>{{ $content['letter']['greeting'] }}</p>
        @foreach ($content['letter']['paragraphs'] as $sentences)
            <p>{{ implode(' ', array_column($sentences, 'text')) }}</p>
        @endforeach
        <div class="together">
            <p>{{ $content['letter']['closing'] }}</p>
            <p>{{ $content['letter']['signature'] }}</p>
        </div>
    </div>
@endsection
