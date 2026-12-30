@php
    $detail = isset($exception) ? trim($exception->getMessage()) : '';
    $englishDefaults = ['', 'This action is unauthorized.', 'Forbidden', 'Not Found', 'Conflict', 'Page Expired', 'Too Many Requests', 'Server Error', 'Service Unavailable', 'Unauthorized'];
    $message = in_array($detail, $englishDefaults, true) || ! ($showDetail ?? false) ? $fallback : $detail;
    $previous = url()->previous();
    $canGoBack = $previous !== url()->current();
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | CONTOH PRODUKSI ERP</title>
    <link rel="stylesheet" href="{{ asset('erp.css') }}?v={{ filemtime(public_path('erp.css')) }}">
    <link rel="icon" type="image/png" href="{{ asset('brand/favicon.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('brand/apple-touch-icon.png') }}">
</head>
<body class="error-body">
<main class="error-page">
    <a class="wordmark" href="{{ url('/') }}"><img class="logo" src="{{ asset('brand/logo.png') }}" alt="CONTOH PRODUKSI" width="665" height="240"></a>
    <section class="error-card" aria-labelledby="error-title">
        <p class="error-code tabular" aria-hidden="true">{{ $code }}</p>
        <h1 id="error-title">{{ $title }}</h1>
        <p class="muted">{{ $message }}</p>
        <div class="page-actions">
            @if($canGoBack)<a class="button" href="{{ $previous }}">@include('erp.icon', ['name' => 'arrow-left'])Kembali</a>@endif
            <a class="button {{ $canGoBack ? 'secondary' : '' }}" href="{{ url('/') }}">@include('erp.icon', ['name' => 'dashboard'])Ke dashboard</a>
        </div>
    </section>
    <p class="error-foot muted">Kode {{ $code }}</p>
</main>
</body>
</html>
