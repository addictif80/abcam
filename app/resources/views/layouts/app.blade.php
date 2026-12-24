<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="color-scheme" content="dark">
    <title>@yield('title', 'NVR')</title>
    <style>
        :root{--bg:#0e1217;--card:#18202a;--line:#2b3744;--txt:#e8edf2;--mut:#9fb0c0;--acc:#2f7dd1;--err:#ff8a8a}
        *{box-sizing:border-box}
        body{margin:0;font-family:system-ui,sans-serif;background:var(--bg);color:var(--txt);min-height:100dvh}
        main{max-width:34rem;margin:0 auto;padding:1.25rem 1rem 5rem}
        h1{font-size:1.35rem;margin:.5rem 0 1rem}
        label{display:block;margin:1rem 0 .25rem;font-weight:600}
        input,button{width:100%;padding:.8rem;border-radius:.6rem;border:1px solid var(--line);background:var(--card);color:inherit;font:inherit}
        button{background:var(--acc);border:0;margin-top:1.25rem;font-weight:600}
        button.link{background:none;border:0;color:var(--mut);width:auto;margin:0;padding:.4rem}
        .err{color:var(--err);margin:.4rem 0 0}
        .muted{color:var(--mut)}
        header.bar{display:flex;justify-content:space-between;align-items:center;padding:.6rem 1rem;border-bottom:1px solid var(--line)}
        header.bar form{margin:0}
    </style>
</head>
<body>
@yield('bar')
<main>@yield('content')</main>
</body>
</html>
