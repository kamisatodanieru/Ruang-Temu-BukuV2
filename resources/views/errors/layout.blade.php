<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Terjadi Kesalahan') — Ruang Temu Buku</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        :root {
            --bg-canvas: #FAF7F2;
            --bg-surface: #FFFFFF;
            --border-subtle: #E6E0D4;
            --ink-primary: #1C1917;
            --ink-secondary: #57534E;
            --ink-muted: #8A8275;
            --accent-primary: #1F4B3B;
            --accent-primary-hover: #16382B;
            --accent-soft: #EBF3F0;
            --accent-warm: #C26343;
            --shadow-card: 0 2px 6px rgba(28, 25, 23, 0.04), 0 18px 40px -10px rgba(28, 25, 23, 0.08);
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --bg-canvas: #121311;
                --bg-surface: #1A1C19;
                --border-subtle: #2A2E29;
                --ink-primary: #F4F1EA;
                --ink-secondary: #A8A29E;
                --ink-muted: #78716C;
                --accent-primary: #4D9A7F;
                --accent-primary-hover: #62B094;
                --accent-soft: rgba(77, 154, 127, 0.14);
                --accent-warm: #E07A5F;
                --shadow-card: 0 20px 50px -12px rgba(0, 0, 0, 0.55);
            }
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background-color: var(--bg-canvas);
            background-image:
                radial-gradient(circle at 18% 12%, rgba(194, 99, 67, 0.06), transparent 42%),
                radial-gradient(circle at 82% 88%, rgba(31, 75, 59, 0.07), transparent 45%);
            color: var(--ink-primary);
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            line-height: 1.6;
        }

        .card {
            width: 100%;
            max-width: 30rem;
            background-color: var(--bg-surface);
            border: 1px solid var(--border-subtle);
            border-radius: 1.25rem;
            padding: 2.25rem 2rem;
            box-shadow: var(--shadow-card);
            text-align: center;
        }

        .brand {
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.16em;
            text-transform: uppercase;
            color: var(--ink-muted);
            margin-bottom: 1.25rem;
        }

        .badge {
            display: inline-block;
            padding: 0.3rem 0.85rem;
            border-radius: 9999px;
            background-color: var(--accent-soft);
            color: var(--accent-primary);
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        h1 {
            margin: 1rem 0 0.75rem;
            font-family: Georgia, Cambria, "Times New Roman", Times, serif;
            font-size: 1.65rem;
            font-weight: 600;
            line-height: 1.25;
            color: var(--ink-primary);
        }

        p {
            margin: 0 0 1.75rem;
            font-size: 0.94rem;
            color: var(--ink-secondary);
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 0.75rem;
        }

        .btn-primary,
        .btn-secondary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.65rem 1.2rem;
            border-radius: 0.75rem;
            font-size: 0.875rem;
            font-weight: 600;
            text-decoration: none;
            transition: opacity 0.2s ease, background-color 0.2s ease;
        }

        .btn-primary {
            background-color: var(--accent-primary);
            color: #FFFFFF;
        }

        .btn-primary:hover {
            background-color: var(--accent-primary-hover);
        }

        .btn-secondary {
            background-color: transparent;
            border: 1px solid var(--border-subtle);
            color: var(--ink-primary);
        }

        .btn-secondary:hover {
            opacity: 0.82;
        }
    </style>
</head>
<body>
    <main class="card" role="main">
        <div class="brand">Ruang Temu Buku</div>
        <span class="badge">@yield('code', 'Informasi')</span>
        <h1>@yield('heading', 'Terjadi Kesalahan')</h1>
        <p>@yield('message', 'Permintaan Anda tidak dapat diproses saat ini.')</p>
        <div class="actions">
            @yield('actions')
        </div>
    </main>
</body>
</html>
