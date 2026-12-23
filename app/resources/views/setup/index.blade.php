<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Installation</title>
    <style>
        body{font-family:system-ui,sans-serif;margin:0;background:#101418;color:#e8edf2}
        main{max-width:30rem;margin:0 auto;padding:1.25rem}
        label{display:block;margin:1rem 0 .25rem;font-weight:600}
        input,textarea,button{width:100%;box-sizing:border-box;padding:.75rem;border-radius:.5rem;border:1px solid #3a4652;background:#1a2129;color:inherit;font:inherit}
        button{background:#2f7dd1;border:0;margin-top:1.25rem;font-weight:600}
        .err{color:#ff8a8a;margin:.25rem 0 0}
        small{color:#9fb0c0}
    </style>
</head>
<body>
<main>
    <h1>Installation du NVR</h1>
@if(! $unlocked)
    <p>Saisissez le jeton d'installation affiché dans le terminal par <code>install.sh</code>.</p>
    <form method="post" action="/installation/jeton">
        @csrf
        <label for="token">Jeton d'installation</label>
        <input id="token" name="token" type="password" autocomplete="off" required>
        @error('token')<p class="err">{{ $message }}</p>@enderror
        <button>Continuer</button>
    </form>
@else
    <form method="post" action="/installation/terminer">
        @csrf
        <label for="domain">Nom de domaine public</label>
        <input id="domain" name="domain" value="{{ old('domain') }}" placeholder="cameras.exemple.fr" required>
        <small>Utilisé pour les liens, les cookies et les notifications. Le certificat est géré par Nginx Proxy Manager.</small>
        @error('domain')<p class="err">{{ $message }}</p>@enderror

        <label for="trusted_proxies">IP de Nginx Proxy Manager</label>
        <textarea id="trusted_proxies" name="trusted_proxies" rows="2" required>{{ old('trusted_proxies') }}</textarea>
        <small>Seules ces adresses sont crues pour l'IP réelle du visiteur (X-Forwarded-For).</small>
        @error('trusted_proxies')<p class="err">{{ $message }}</p>@enderror

        <label for="scan_subnets">Sous-réseaux caméras autorisés au balayage</label>
        <textarea id="scan_subnets" name="scan_subnets" rows="2" placeholder="192.168.10.0/24" required>{{ old('scan_subnets') }}</textarea>
        @error('scan_subnets')<p class="err">{{ $message }}</p>@enderror

        <button>Terminer l'installation</button>
    </form>
@endif
</main>
</body>
</html>
