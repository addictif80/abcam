@extends('layouts.app')
@section('guest', '1')
@section('title', 'Invitation')
@section('content')
    <h1>Cette invitation est destinée à un autre compte</h1>
    <p>Vous êtes connecté(e) avec un autre compte que celui de l'invitation. Déconnectez-vous, puis rouvrez le lien avec le bon compte.</p>
    <form method="post" action="/deconnexion">@csrf<button class="sec">Me déconnecter</button></form>
@endsection
