<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Segue o modo claro/escuro do sistema, antes de a página desenhar (evita o piscar) --}}
        <script>
            (function() {
                if (window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.classList.add('dark');
                }
            })();
        </script>

        {{-- Cor de fundo da página conforme o tema definido em app.css --}}
        <style>
            html {
                background-color: oklch(0.97 0.012 250);
            }

            html.dark {
                background-color: oklch(0.2 0.045 262);
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Financeiro') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
