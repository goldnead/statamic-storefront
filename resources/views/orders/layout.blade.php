<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <style>
        @page { size: A4; margin: 16mm; }
        body { max-width: 178mm; margin: 2rem auto; padding: 0 1rem; color: black; background: white; font: 11pt/1.5 system-ui, sans-serif; }
        nav { display: flex; flex-wrap: wrap; gap: .75rem; justify-content: flex-end; }
        button { padding: .5rem 1rem; font: inherit; cursor: pointer; }
        address { white-space: pre-line; font-style: normal; margin: 2rem 0; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: .5rem; border-bottom: 1px solid; text-align: left; overflow-wrap: anywhere; }
        .number { text-align: right; }
        tr { break-inside: avoid; }
        h1, h2 { break-after: avoid; }
        @media print {
            body { margin: 0; padding: 0; }
            nav, [role="status"] { display: none; }
        }
    </style>
</head>
<body>
    <nav>
        @yield('actions')
        <button type="button" onclick="window.print()">{{ __('storefront::orders.print') }}</button>
    </nav>
    @yield('content')
</body>
</html>
