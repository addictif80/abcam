<?php

namespace App\Http\Controllers;

use App\Jobs\SendPush;
use App\Support\Audit;
use App\Support\Push\PushEndpoint;
use App\Support\Push\Subscriptions;
use App\Support\Push\Vapid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PushController extends Controller
{
    /** Clé publique VAPID (publique par nature) : le navigateur et le service worker en ont besoin pour s'abonner. */
    public function key(): JsonResponse
    {
        return response()->json(['key' => Vapid::publicKey()])->header('Cache-Control', 'no-store');
    }

    public function subscribe(Request $request): JsonResponse
    {
        $in = $request->only(['endpoint', 'keys', 'expirationTime']);
        if ($errors = Subscriptions::validate($in)) {
            return response()->json(['errors' => $errors], 422);
        }
        $id = Subscriptions::upsert($request->user(), $in, $request);
        DB::table('notification_prefs')->insertOrIgnore(['user_id' => $request->user()->id, 'enabled' => true]);
        Audit::record('push_subscribed', $request->user()->id, $request->user()->login, "appareil $id");

        return response()->json(['ok' => true, 'id' => $id]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $ep = (string) $request->input('endpoint');
        $n = DB::table('push_subscriptions')->where('user_id', $request->user()->id)->where('endpoint_hash', Subscriptions::hash($ep))->delete();
        if ($n) {
            Audit::record('push_unsubscribed', $request->user()->id, $request->user()->login);
        }

        return response()->json(['ok' => true, 'removed' => $n]);
    }

    public function removeDevice(Request $request, int $device): JsonResponse
    {
        abort_unless(DB::table('push_subscriptions')->where('id', $device)->where('user_id', $request->user()->id)->delete() === 1, 404);

        return response()->json(['ok' => true]);
    }

    /**
     * Renouvellement envoyé par le service worker (`pushsubscriptionchange`) : pas de session. L'ancien abonnement est reconnu par son adresse ET son secret
     * d'authentification (preuve de possession des deux) ; la nouvelle adresse est contrôlée comme toute autre.
     */
    public function renew(Request $request): JsonResponse
    {
        $old = $request->input('old_endpoint');
        $oldAuth = $request->input('old_auth');
        $new = $request->input('subscription');
        if (! is_string($old) || ! is_string($oldAuth) || ! is_array($new) || Subscriptions::validate($new)) {
            return response()->json(['ok' => false], 422);
        }
        $row = DB::table('push_subscriptions')->where('endpoint_hash', Subscriptions::hash($old))->first();
        $plain = $row ? Subscriptions::plain($row->id) : null;
        if (! $plain || ! hash_equals($plain['auth'], $oldAuth)) {
            return response()->json(['ok' => false], 404);
        }
        $user = \App\Models\User::find($row->user_id);
        abort_unless($user && ! $user->isDisabled(), 404);
        DB::transaction(function () use ($row, $new, $user, $request) {
            DB::table('push_subscriptions')->where('endpoint_hash', Subscriptions::hash($new['endpoint']))->where('id', '!=', $row->id)->delete();
            DB::table('push_subscriptions')->where('id', $row->id)->delete();
            Subscriptions::upsert($user, $new, $request);
        });
        Audit::record('push_renewed', $user->id, $user->login);

        return response()->json(['ok' => true]);
    }

    /** Notification de test vers les appareils DE LA PERSONNE connectée. */
    public function test(Request $request): JsonResponse
    {
        $ids = DB::table('push_subscriptions')->where('user_id', $request->user()->id)->pluck('id');
        abort_if($ids->isEmpty(), 422, 'Aucun appareil enregistré : activez d\'abord les notifications sur cet appareil.');
        foreach ($ids as $id) {
            SendPush::dispatch($id, ['title' => 'Test des notifications', 'body' => 'Si vous lisez ceci, les notifications fonctionnent sur cet appareil.', 'tag' => 'test', 'url' => '/notifications', 'ts' => time()], 120);
        }
        DB::table('notification_log')->insert(['user_id' => $request->user()->id, 'kind' => 'test', 'outcome' => 'queued']);

        return response()->json(['ok' => true, 'devices' => $ids->count()]);
    }
}
