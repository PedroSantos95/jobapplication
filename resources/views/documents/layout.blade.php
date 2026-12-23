{{-- dompdf reads this, not a browser. Keep to one column and simple CSS. --}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <meta name="author" content="{{ $content['cv']['contact']['name'] }}">
    <style>
        @page { size: A4 portrait; margin: 15mm 18mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; line-height: 1.2; color: #1a1a1a; }
        h1, h2, h3, p, ul { margin: 0; padding: 0; }
        h1, h2, h3, p, li { overflow-wrap: anywhere; }
        h1 { font-size: 17pt; line-height: 1.2; }
        h2 { font-size: 10.5pt; margin-top: 10pt; margin-bottom: 4pt; padding-bottom: 2pt; border-bottom: 0.6pt solid #8a8a8a; page-break-after: avoid; }
        h3 { font-size: 9.5pt; page-break-after: avoid; }
        a { color: inherit; text-decoration: none; }
        ul { padding-left: 11pt; }
        li { margin-top: 2pt; page-break-inside: avoid; }
        .muted { color: #4a4a4a; }
        .contact { margin-top: 3pt; }
        .next { margin-top: 7pt; }
        .together { page-break-inside: avoid; }
        .letter { font-size: 10pt; line-height: 1.4; }
        .letter p { margin-bottom: 10pt; orphans: 2; widows: 2; }
        .letter .contact p { margin-bottom: 0; }
        .letter .contact { margin-bottom: 26pt; }
    </style>
</head>
<body>
@yield('body')
</body>
</html>
