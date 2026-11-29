<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
               background: #180830; color: #f4f1ff; }
        main { max-width: 440px; margin: 24px; padding: 32px; border-radius: 16px; background: #24124a; text-align: center; }
        h1 { font-size: 22px; margin: 0 0 12px; }
        p { line-height: 1.5; margin: 0 0 20px; color: #d8d0f5; }
        button { font: inherit; font-weight: 600; padding: 12px 28px; border: 0; border-radius: 999px;
                 background: #b69cff; color: #180830; cursor: pointer; }
        a { color: #b69cff; }
    </style>
</head>
<body>
<main>
    <h1>{{ $title }}</h1>
    <p>{{ $message }}</p>
    @isset($action)
        <form method="POST" action="{{ $action }}">
            <button type="submit">{{ $button }}</button>
        </form>
    @endisset
    <p style="margin:20px 0 0;font-size:14px"><a href="{{ config('crm.public_url') ?: '/' }}">{{ parse_url((string) (config('crm.public_url') ?: config('app.url')), PHP_URL_HOST) }}</a></p>
</main>
</body>
</html>
