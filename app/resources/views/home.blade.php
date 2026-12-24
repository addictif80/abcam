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
    <p class="muted">La grille en direct arrive dans le prochain lot.</p>
    @if(auth()->user()->isAdmin())<p><a href="/cameras">Gérer les caméras</a></p>@endif
@endsection
