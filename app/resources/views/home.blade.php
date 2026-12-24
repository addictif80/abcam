@extends('layouts.app')
@section('title', 'Direct')
@section('bar')
<header class="bar">
    <strong>NVR</strong>
    <form method="post" action="/deconnexion">@csrf<button class="link">Déconnexion ({{ auth()->user()->login }})</button></form>
</header>
@endsection
@section('content')
    <h1>Direct</h1>
    <p class="muted">Aucune caméra pour l'instant. L'ajout de caméras arrive dans le prochain lot de la phase 1.</p>
@endsection
