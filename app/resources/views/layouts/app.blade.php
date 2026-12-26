<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#0e1217">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NVR">
    <script src="{{ \App\Support\Assets::js('pwa.js') }}" defer></script>
    <title>@yield('title', 'NVR')</title>
    <style>
        :root{--bg:#0e1217;--card:#18202a;--line:#2b3744;--txt:#e8edf2;--mut:#9fb0c0;--acc:#2f7dd1;--err:#ff8a8a}
        *{box-sizing:border-box}
        [hidden]{display:none !important}
        .err:empty{display:none}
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
        .ptz{position:absolute;left:0;right:0;bottom:3.6rem;display:flex;gap:1rem;align-items:flex-end;justify-content:space-between;padding:.6rem;pointer-events:none;flex-wrap:wrap}
        .ptz>*{pointer-events:auto}
        .pad{width:9.5rem;height:9.5rem;border-radius:50%;background:#0009;border:2px solid #fff6;position:relative;touch-action:none;user-select:none}
        .knob{position:absolute;width:3.2rem;height:3.2rem;border-radius:50%;background:#fffc;left:50%;top:50%;transform:translate(-50%,-50%);pointer-events:none}
        .zoombtns{display:flex;flex-direction:column;gap:.5rem}
        .zoombtns button{width:3.4rem;height:3.4rem;margin:0;font-size:1.5rem;touch-action:none;user-select:none}
        .presetbox{flex:1 1 14rem;max-width:30rem;background:#000a;border-radius:.6rem;padding:.4rem}
        .presetbox .row button{margin:0;flex:1}
        .plist{display:flex;gap:.4rem;overflow-x:auto;padding:.4rem 0}
        .pitem{flex:0 0 5.5rem;text-align:center;font-size:.75rem;position:relative}
        .pitem img,.pitem .noimg{width:5.5rem;height:3.1rem;object-fit:cover;border-radius:.3rem;background:#222;display:block;cursor:pointer}
        .pitem .rest{color:#ffb020}
        .pitem button.x{position:absolute;top:0;right:0;width:auto;margin:0;padding:.1rem .4rem;font-size:.8rem}
        .pbwrap{position:relative;background:#000;border-radius:.5rem;overflow:hidden;aspect-ratio:16/9}
        .pbvideo{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;background:#000}
        .pbmsg{position:absolute;inset:auto 0 .5rem 0;text-align:center;color:#ffd37a;text-shadow:0 0 4px #000;pointer-events:none}
        .tl{width:100%;height:72px;margin-top:.5rem;border-radius:.4rem;background:#111a;touch-action:none;display:block;cursor:crosshair}
        .pbgrid{display:grid;gap:.4rem;grid-template-columns:repeat(auto-fit,minmax(min(100%,22rem),1fr))}
        .lane .lanelabel{position:absolute;top:.3rem;left:.4rem;z-index:2;font-size:.75rem;padding:.1rem .45rem;border-radius:.6rem;background:#000a;pointer-events:none}
        .lane.nodata .pbvideo{opacity:.25}
        .lane .lanemsg{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#ffd37a;text-shadow:0 0 4px #000;pointer-events:none;text-align:center;padding:1rem}
        .chips{display:flex;gap:.3rem;flex-wrap:wrap;margin-bottom:.5rem}
        .chip{width:auto;margin:0;padding:.3rem .7rem;border-radius:1rem;font-size:.85rem;background:transparent;border:1px solid var(--line);color:inherit}
        .chip[aria-pressed=true]{background:#1f3a5c;border-color:#2f7dd1}
        .tlwrap{position:relative}
        .tlpop{position:absolute;bottom:100%;z-index:5;background:#000d;border:1px solid var(--line);border-radius:.4rem;padding:.2rem;pointer-events:none;font-size:.72rem;text-align:center}
        .tlpop img{display:block;width:160px;height:auto;min-height:40px;background:#222}
        .evsel{display:flex;gap:.6rem;align-items:center;margin-top:.5rem;padding:.4rem;border:1px solid var(--line);border-radius:.5rem;background:var(--card)}
        .evsel img{width:6.5rem;aspect-ratio:16/9;object-fit:cover;border-radius:.3rem;background:#222}
        .actions{margin-top:.6rem;padding:.5rem;border:1px solid var(--line);border-radius:.5rem}
        .actions .row{margin:.25rem 0;gap:.3rem;align-items:center}
        .actions input[type=text]{flex:1 1 8rem;width:auto;padding:.4rem}
        .pbctl{margin-top:.5rem;gap:.3rem}.pbctl>*{flex:0 1 auto}.pbctl select{width:auto;padding:.4rem}
        .gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(9.5rem,1fr));gap:.5rem}
        .evcard{position:relative;background:var(--card);border:1px solid var(--line);border-radius:.5rem;overflow:hidden;cursor:pointer}
        .evcard img,.evcard .noimg{width:100%;aspect-ratio:16/9;object-fit:cover;display:block;background:#222}
        .evcard .cap{padding:.3rem .4rem;font-size:.78rem}.evcard .cap b{display:block;font-size:.85rem}
        .evcard .lk{position:absolute;top:.2rem;right:.3rem}
        .evmedia{flex:1;min-height:0;position:relative;display:flex;align-items:center;justify-content:center;background:#000}
        .evimg{position:relative;max-width:100%;max-height:100%;display:inline-block}
        .evimg img{max-width:100%;max-height:calc(100dvh - 9rem);display:block}
        .evbox{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}
        #evclip{max-width:100%;max-height:calc(100dvh - 9rem)}
        .ptz.collapsed{display:none}
        /* Téléphone (portrait ou écran étroit) : l'image en haut, les commandes EN DESSOUS dans une zone qui défile — jamais par-dessus l'image. */
        @media (max-width:700px), (orientation:portrait){
            .ptz{position:static;max-height:46dvh;overflow-y:auto;overscroll-behavior:contain;background:#000;border-top:1px solid var(--line);padding:.5rem;justify-content:center}
            .full video{min-height:30dvh}
            .pad{width:8.5rem;height:8.5rem}
            .presetbox{flex:1 1 100%;max-width:none}
        }
        nav.tabs{position:fixed;bottom:0;left:0;right:0;display:flex;background:var(--card);border-top:1px solid var(--line);padding-bottom:env(safe-area-inset-bottom)}
        nav.tabs a{flex:1;text-align:center;padding:.8rem 0;color:var(--mut);text-decoration:none}
        nav.tabs a.on{color:var(--txt);font-weight:600}
        header.bar{display:flex;justify-content:space-between;align-items:center;padding:.6rem 1rem;border-bottom:1px solid var(--line)}
        header.bar form{margin:0}
    </style>
</head>
<body data-auth="{{ auth()->check() ? 1 : 0 }}">
@yield('bar')
<main>@yield('content')</main>
@stack('scripts')
</body>
</html>
