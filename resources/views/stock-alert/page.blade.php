<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('storefront::alerts.'.$message) }}</title>
</head>
<body>
    <main>
        <h1>{{ __('storefront::alerts.'.$message) }}</h1>
        @if ($button)
            <form method="post">
                @csrf
                <button type="submit">{{ __('storefront::alerts.'.$message) }}</button>
            </form>
        @endif
    </main>
</body>
</html>
