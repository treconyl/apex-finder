<!DOCTYPE html>
<html lang="{{ $config['locale'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>ApexFinder</title>
    <link rel="stylesheet" href="{{ $asset('apexfinder.css') }}">
    {{-- Apply the saved theme before first paint so dark mode does not flash. --}}
    <script>
        (function () {
            var t = localStorage.getItem('apexfinder.theme');
            if (t === 'dark' || (!t && matchMedia('(prefers-color-scheme: dark)').matches)) document.documentElement.classList.add('af-dark');
        })();
    </script>
</head>
<body class="af-body">
    <div id="apexfinder"></div>
    <script id="apexfinder-config" type="application/json">@json($config)</script>
    <script src="{{ $asset('apexfinder.js') }}"></script>
    <noscript>ApexFinder needs JavaScript.</noscript>
</body>
</html>
