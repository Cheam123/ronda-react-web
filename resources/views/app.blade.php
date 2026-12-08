<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Ronda: your simple, reliable partner for every F&amp;B field team round.">
    <meta name="theme-color" content="#0D729E">

    {{-- Apply the saved (or system) theme before first paint so dark never flashes light.
         Same rule as resources/js/lib/theme.ts. --}}
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('ronda-theme');
                var dark = saved === 'dark' || (saved !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches);
                var root = document.documentElement;
                root.dataset.theme = dark ? 'dark' : 'light';
                root.style.colorScheme = dark ? 'dark' : 'light';
                if (dark) document.querySelector('meta[name="theme-color"]').setAttribute('content', '#121823');
            } catch (e) {}
        })();
    </script>

    <link rel="icon" href="{{ asset('assets/brand/favicon.ico') }}" sizes="any">
    <link rel="apple-touch-icon" href="{{ asset('assets/brand/apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">

    {{-- Typefaces of the redesigned pages (resources/scss/ronda/_surface.scss),
         plus IBM Plex Sans: Bootstrap's body font (resources/scss/_variables.scss)
         for text the surface styles don't set. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans:wght@300;400;500;600;700&family=Instrument+Sans:wght@400;500;600;700&family=Instrument+Serif&display=swap">

    @routes
    @viteReactRefresh
    @vite(['resources/js/app.tsx', "resources/js/Pages/{$page['component']}.tsx"])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
