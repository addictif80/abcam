<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use App\Support\Invitations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Côté PERSONNE INVITÉE. Le lien n'authentifie personne : il ouvre une page d'accueil, mémorise l'invitation dans la session, puis envoie vers la connexion habituelle (annuaire + code par e-mail).
 * Les droits préparés ne s'appliquent qu'à la fin d'une connexion RÉUSSIE du compte invité (identifiant et adresse e-mail de l'annuaire identiques à l'invitation).
 * Toute invitation invalide (inconnue, expirée, déjà utilisée, révoquée) donne la même réponse : on ne renseigne personne sur ce qui existe.
 */
class InvitationController extends Controller
{
    public function show(Request $request, string $token)
    {
        $inv = Invitations::byToken($token);
        if (! Invitations::usable($inv)) {
            \App\Support\Security::failure('invitation_invalid');              // lien deviné ou périmé : compte pour fail2ban, sans écriture en base
            return response()->view('invitation.invalid', [], 404)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $user = Auth::user();
        if ($user) {
            // Déjà connecté : c'est la bonne personne (droits appliqués tout de suite) ou une autre.
            if (Invitations::belongsTo($inv, (string) $user->login, $user->email) && Invitations::accept($user, $inv) === 'ok') {
                return redirect('/bienvenue');
            }

            return response()->view('invitation.other', ['name' => $inv->name], 403)->header('Cache-Control', 'no-store');
        }
        Invitations::remember($request, $inv);

        return response()->view('invitation.show', ['name' => $inv->name ?: $inv->login, 'login' => $inv->login, 'count' => count(Invitations::rights($inv)), 'until' => $inv->expires_at, 'tz' => config('nvr.timezone')])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** « Se connecter » depuis l'invitation : la page de connexion s'ouvre avec l'identifiant de l'invitation. */
    public function login(Request $request)
    {
        $inv = Invitations::fromSession($request);
        if (! $inv) {
            return redirect('/connexion');
        }

        return redirect('/connexion')->withInput(['login' => $inv->login]);
    }

    /** Page d'accueil guidée, après acceptation. */
    public function welcome(Request $request)
    {
        $u = $request->user();
        $cams = DB::table('camera_user as cu')->join('cameras as c', 'c.id', '=', 'cu.camera_id')->where('cu.user_id', $u->id)->orderBy('c.id')->get(['c.name', 'cu.can_ptz', 'cu.can_export'])
            ->map(fn ($c) => $c->name.($c->can_ptz ? ' · PTZ' : '').($c->can_export ? ' · export' : ''))->all();

        return view('welcome', ['name' => $u->name ?: $u->login, 'login' => $u->login, 'cameras' => $cams, 'role' => $u->role, 'admin' => $u->isAdmin()]);
    }
}
