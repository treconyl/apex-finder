<!DOCTYPE html>
<html lang="{{ $config['locale'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>ApexFinder</title>
    <link rel="stylesheet" href="{{ $asset('apexfinder.css') }}">
    {{-- Dark mode follows the system, before first paint so it does not flash; a host can force it with ?theme=light|dark. --}}
    <script>
        (function () {
            var forced = new URLSearchParams(location.search).get('theme');
            if (forced !== 'light' && forced !== 'dark') forced = null;
            var m = matchMedia('(prefers-color-scheme: dark)');
            var apply = function () { document.documentElement.classList.toggle('af-dark', forced ? forced === 'dark' : m.matches); };
            apply();
            if (!forced && m.addEventListener) m.addEventListener('change', apply);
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
