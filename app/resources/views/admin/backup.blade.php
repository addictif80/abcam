@extends('layouts.app')
@section('title', 'Sauvegarde hors site')
@section('content')
@php
    $fmt = fn ($iso) => $iso ? \Carbon\CarbonImmutable::parse($iso, 'UTC')->setTimezone($tz)->format('d/m/Y H:i') : '—';
    $b = $s['backup'] ?? []; $c = $s['check'] ?? []; $r = $s['restore_test'] ?? []; $i = $s['integrity'] ?? [];
    $badge = fn ($ok) => $ok === true ? 'ok' : ($ok === false ? 'bad' : 'warn');
    $mo = fn ($n) => number_format(round(($n ?? 0) / 1048576), 0, ',', ' ').' Mo';
@endphp
<div id="bk">
    <div class="pagehead"><div><h1>Sauvegarde hors site</h1><p class="sub">Événements et clips verrouillés, base de données, configuration et clés : copie chiffrée ailleurs, avec contrôle de fiabilité.</p></div></div>

    @if(! $configured)
        <div class="card" style="border-color:var(--warn)">
            <b>Pas encore configurée.</b> La destination et ses identifiants se règlent en ligne de commande (ils ne transitent jamais par le web) :
            <pre style="margin:.5rem 0 0;white-space:pre-wrap">sudo /opt/nvr/venv/bin/python -m nvr_core.backup setup</pre>
            <p class="muted" style="margin:.5rem 0 0">Serveur SSH / NAS (par Tailscale), stockage S3 ou serveur restic. Le mot de passe de chiffrement est généré et affiché <b>une seule fois</b>. Voir <code>docs/SAUVEGARDE.md</code>.</p>
        </div>
    @else
        @if(count($alerts))
            <div class="card" style="border-color:var(--bad)" role="alert"><b>À traiter</b><ul style="margin:.3rem 0 0 1.1rem;padding:0">@foreach($alerts as $a)<li>{{ $a }}</li>@endforeach</ul></div>
        @else
            <div class="card" style="border-color:rgba(61,220,151,.4)"><b style="color:var(--ok)">Tout va bien.</b> <span class="muted">Dernière sauvegarde réussie : {{ $fmt($b['last_ok_at'] ?? null) }}.</span></div>
        @endif

        <div class="kpis">
            <div class="kpi"><div class="k">Dépôt</div><div class="v" style="font-size:1.15rem">{{ ['sftp' => 'Serveur SSH', 's3' => 'Stockage S3', 'rest' => 'Serveur restic', 'local' => 'Dossier local'][$s['repo']['kind'] ?? 'local'] ?? '—' }}</div><div class="d" style="max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="{{ $s['repo']['display'] ?? '' }}">{{ $s['repo']['display'] ?? '' }}</div>@if(($s['repo']['kind'] ?? '') === 'local')<div class="d up">Pas hors site</div>@endif</div>
            <div class="kpi"><div class="k">Dernière sauvegarde</div><div class="v" style="font-size:1.15rem">{{ $fmt($b['last_ok_at'] ?? null) }}</div><div class="d">@if(!empty($b['locked_files'])){{ $b['locked_files'] }} fichiers verrouillés · {{ $mo($b['added_bytes'] ?? 0) }} ajoutés · {{ $b['duration_s'] ?? 0 }} s @else — @endif</div></div>
            <div class="kpi"><div class="k">Contrôle du dépôt</div><div class="v" style="font-size:1.15rem">{{ $fmt($c['at'] ?? null) }}</div><div class="d"><span class="badge {{ $badge($c['ok'] ?? null) }}">{{ ($c['ok'] ?? null) === true ? 'conforme ('.($c['subset'] ?? '').')' : (($c['ok'] ?? null) === false ? 'ÉCHEC' : 'jamais fait') }}</span></div></div>
            <div class="kpi"><div class="k">Essai de restauration</div><div class="v" style="font-size:1.15rem">{{ $fmt($r['at'] ?? null) }}</div><div class="d"><span class="badge {{ $badge($r['ok'] ?? null) }}">{{ ($r['ok'] ?? null) === true ? 'réussi ('.($r['files'] ?? 0).' fichiers)' : (($r['ok'] ?? null) === false ? 'ÉCHEC' : 'jamais fait') }}</span></div></div>
            <div class="kpi"><div class="k">Intégrité locale</div><div class="v" style="font-size:1.15rem">{{ $fmt($i['at'] ?? null) }}</div><div class="d"><span class="badge {{ $badge($i['ok'] ?? null) }}">{{ ($i['ok'] ?? null) === true ? 'intacte' : (($i['ok'] ?? null) === false ? 'COMPROMISE' : 'jamais vérifiée') }}</span>@if(isset($i['rows'])) · {{ number_format($i['rows'], 0, ',', ' ') }} lignes @endif</div></div>
        </div>

        <div class="card">
            <h2 style="margin-top:0">Actions</h2>
            <div class="row" style="gap:.4rem">
                @foreach($labels as $k => $l)<button type="button" class="sec sm js-bk" data-action="{{ $k }}" style="margin:0">{{ $k === 'run' ? 'Sauvegarder maintenant' : $l }}</button>@endforeach
            </div>
            <div id="bk_msg" class="muted" style="margin-top:.5rem" aria-live="polite"></div>
            <p class="muted" style="font-size:.8rem;margin:.6rem 0 0">Sauvegarde chaque nuit à 3 h 20 · vérification d'intégrité à 4 h 40 · contrôle du dépôt chaque jour (une part des données, tout couvert en une semaine) · essai de restauration le 1<sup>er</sup> du mois.</p>
        </div>

        @foreach(['backup' => ['Sauvegarde', $b], 'check' => ['Contrôle du dépôt', $c], 'restore_test' => ['Essai de restauration', $r]] as $key => [$label, $x])
            @if(($x['ok'] ?? null) === false)
                <div class="card"><b>{{ $label }} : échec</b> <span class="muted">({{ $fmt($x['at'] ?? null) }} · {{ $x['error'] ?? '?' }})</span>
                    @if(!empty($x['detail']))<div class="muted" style="margin-top:.3rem;font-size:.86rem">{{ $x['detail'] }}</div>@endif
                    @foreach(($x['problems'] ?? []) as $p)<div class="err" style="margin:.2rem 0 0">{{ $p }}</div>@endforeach</div>
            @endif
        @endforeach
        @if(($r['ok'] ?? null) === true && !empty($r['details']))
            <div class="card"><b>Dernier essai de restauration</b>@foreach($r['details'] as $d)<div class="muted" style="font-size:.86rem">✔ {{ $d }}</div>@endforeach</div>
        @endif
        @if(($i['ok'] ?? null) === false)
            <div class="card" style="border-color:var(--bad)"><b>Intégrité compromise</b>
                <div class="muted" style="font-size:.86rem">Chaîne : {{ ($i['chain_ok'] ?? false) ? 'intacte' : 'ROMPUE ('.($i['chain_reason'] ?? '').')' }} · Ancre hors site : {{ ($i['anchor_ok'] ?? true) ? 'présente' : 'ABSENTE de la chaîne locale (base réécrite depuis la sauvegarde ?)' }}</div>
                @foreach(($i['mismatched'] ?? []) as $f)<div class="err" style="margin:.2rem 0 0">Modifié : {{ $f }}</div>@endforeach
                @foreach(($i['missing'] ?? []) as $f)<div class="err" style="margin:.2rem 0 0">Disparu sans trace : {{ $f }}</div>@endforeach
                <p class="muted" style="font-size:.82rem;margin:.5rem 0 0">Ne purgez rien. Comparez avec la sauvegarde hors site (docs/SAUVEGARDE.md, « Que faire si l'intégrité est compromise »).</p></div>
        @endif
    @endif
</div>
<script src="{{ \App\Support\Assets::js('backup.js') }}" defer></script>
@endsection
