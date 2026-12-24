<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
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
        .card{background:var(--card);border:1px solid var(--line);border-radius:.8rem;padding:.8rem;margin:.6rem 0}
        .row{display:flex;gap:.6rem;align-items:center;flex-wrap:wrap}
        .row>*{flex:1 1 auto;width:auto}
        .badge{display:inline-block;font-size:.75rem;padding:.1rem .5rem;border-radius:1rem;border:1px solid var(--line);color:var(--mut)}
        .badge.ok{color:#7ee0a0;border-color:#2d6b45}.badge.warn{color:#ffd37a;border-color:#7a5c1e}.badge.bad{color:var(--err);border-color:#7a2d2d}
        button.sec{background:var(--card);border:1px solid var(--line)}
        button.sm{width:auto;margin:0;padding:.4rem .8rem;font-size:.9rem}
        progress{width:100%}
        img.snap{max-width:100%;border-radius:.5rem;margin-top:.5rem}
        main.wide{max-width:100%}
        .toolbar{display:flex;gap:.4rem;flex-wrap:wrap;margin-bottom:.6rem}
        .toolbar select{width:auto;flex:1 1 7rem;padding:.5rem;border-radius:.6rem;border:1px solid var(--line);background:var(--card);color:inherit;font:inherit}
        .grid{display:grid;gap:.4rem}
        .tile{position:relative;aspect-ratio:16/9;background:#000;border-radius:.5rem;overflow:hidden;border:2px solid transparent}
        .tile video{width:100%;height:100%;object-fit:contain;display:block;background:#000}
        .tile .lbl{position:absolute;left:.4rem;bottom:.3rem;right:.4rem;display:flex;justify-content:space-between;gap:.3rem;font-size:.8rem;text-shadow:0 0 4px #000;pointer-events:none}
        .tile.hl{border-color:#ffb020;box-shadow:0 0 0 3px rgba(255,176,32,.5)}
        .tile.sel{border-color:var(--acc)}
        .tile.editing{outline:2px dashed var(--mut);cursor:grab}
        .pager{display:flex;justify-content:center;align-items:center;gap:1rem;margin:.6rem 0}
        .full{position:fixed;inset:0;background:#000;z-index:50;display:flex;flex-direction:column}
        .full[hidden]{display:none}
        .full video{flex:1;width:100%;min-height:0;object-fit:contain}
        .fullbar{display:flex;gap:.6rem;align-items:center;justify-content:space-between;padding:.6rem;padding-bottom:calc(.6rem + env(safe-area-inset-bottom));background:#0008}
        nav.tabs{position:fixed;bottom:0;left:0;right:0;display:flex;background:var(--card);border-top:1px solid var(--line);padding-bottom:env(safe-area-inset-bottom)}
        nav.tabs a{flex:1;text-align:center;padding:.8rem 0;color:var(--mut);text-decoration:none}
        nav.tabs a.on{color:var(--txt);font-weight:600}
        header.bar{display:flex;justify-content:space-between;align-items:center;padding:.6rem 1rem;border-bottom:1px solid var(--line)}
        header.bar form{margin:0}
    </style>
</head>
<body>
@yield('bar')
<main>@yield('content')</main>
@stack('scripts')
</body>
</html>
