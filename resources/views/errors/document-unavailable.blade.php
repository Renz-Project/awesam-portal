<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Document unavailable | {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: light; font-family: "Segoe UI", Arial, sans-serif; color: #253349; background: #f3f6fa; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; }
        header { padding: 24px clamp(24px, 6vw, 80px); border-bottom: 1px solid #dce3eb; background: #fff; font-size: 18px; font-weight: 700; }
        main { width: 100%; max-width: 780px; margin: auto; padding: 56px 24px; }
        .notice { border-left: 5px solid #b57b19; padding: 8px 0 8px 32px; }
        .icon { width: 64px; height: 64px; color: #946212; margin-bottom: 24px; }
        h1 { margin: 0 0 16px; font-size: clamp(28px, 5vw, 40px); letter-spacing: -1px; line-height: 1.15; }
        p { max-width: 540px; color: #526176; line-height: 1.7; margin: 0 0 16px; }
        .document { color: #253349; font-weight: 600; overflow-wrap: anywhere; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 28px; }
        a { display: inline-flex; justify-content: center; align-items: center; min-height: 46px; padding: 12px 20px; border: 1px solid #c4cfdd; border-radius: 5px; text-decoration: none; color: #253349; background: #fff; font-weight: 600; }
        a.primary { color: #fff; background: #405189; border-color: #405189; }
        a:hover { background: #e8edf5; }
        a.primary:hover { background: #33416e; }
        a:focus-visible { outline: 3px solid #946212; outline-offset: 4px; }
        footer { padding: 24px; text-align: center; font-size: 13px; color: #526176; }
        @media (max-width: 480px) { .notice { padding-left: 20px; } .actions { flex-direction: column; } }
    </style>
</head>
<body>
    <header>{{ config('app.name', 'Awesam Portal') }}</header>
    <main>
        <section class="notice" aria-labelledby="error-title">
            <svg class="icon" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M38 5H14a4 4 0 0 0-4 4v46a4 4 0 0 0 4 4h36a4 4 0 0 0 4-4V21L38 5Z" />
                <path d="M38 5v16h16M21 31h22M21 39h14M42 39v8" />
                <circle cx="42" cy="52" r="1" fill="currentColor" stroke="none" />
            </svg>
            <h1 id="error-title">We can’t open this document right now</h1>
            @if($documentName)
                <p class="document">{{ $documentName }}</p>
            @endif
            @if($status === 404)
                <p>We couldn’t find this document. Please return to the client and upload the file again if you have a copy.</p>
            @else
                <p>AWS storage is currently unavailable, and this document has no local copy. Please try again later.</p>
            @endif
            <div class="actions">
                <a class="primary" href="{{ url('view-attachment/' . $attachmentId) }}">Try again</a>
                <a href="{{ url('client/' . $clientId) }}">Back to client</a>
            </div>
        </section>
    </main>
    <footer>{{ $status === 404 ? 'Document not found' : 'Document service temporarily unavailable' }} &middot; Error {{ $status }}</footer>
</body>
</html>
