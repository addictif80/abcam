<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Models\User;
use App\Support\Audit;
use App\Support\Auth\Devices;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Comptes et droits par caméra (administrateurs). Le rôle d'un compte de l'annuaire vient de ses groupes : il n'est PAS modifiable ici.
 * Un administrateur de l'annuaire ne touche ni aux administrateurs ni aux comptes locaux : seul le super-administrateur le peut.
 */
class UserAdminController extends Controller
{
    public function page(Request $request)
    {
        $me = $request->user();
        $rights = DB::table('camera_user')->get()->groupBy('user_id');
        $users = User::orderBy('source')->orderBy('login')->get()->map(fn (User $u) => [
            'id' => $u->id, 'login' => $u->login, 'name' => $u->name, 'email' => $u->email, 'source' => $u->source, 'role' => $u->role, 'disabled' => $u->isDisabled(),
            'last' => $u->last_login_at?->utc()->format('Y-m-d H:i:s'), 'editable' => $this->canManage($me, $u), 'me' => $u->id === $me->id,
            'devices' => DB::table('user_devices')->where('user_id', $u->id)->whereNull('revoked_at')->count(),
            'rights' => ($rights[$u->id] ?? collect())->map(fn ($r) => ['camera_id' => $r->camera_id, 'view' => (bool) $r->can_view, 'ptz' => (bool) $r->can_ptz, 'export' => (bool) $r->can_export])->values(),
        ])->values();

        return view('users', [
            'users' => $users, 'cameras' => Camera::orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'tz' => config('nvr.timezone'), 'default' => Settings::get('default_camera_access', 'none'),
        ]);
    }

    private function canManage(User $me, User $target): bool
    {
        if ($target->id === $me->id) {
            return false;                                         // on ne se désactive pas soi-même, on ne s'ôte pas ses droits
        }

        return $me->isSuperAdmin() || ($target->source === 'ldap' && ! $target->isAdmin());
    }

    private function target(Request $request, int $id): User
    {
        $u = User::findOrFail($id);
        abort_unless($this->canManage($request->user(), $u), 403);

        return $u;
    }

    /** Droits d'un compte sur les caméras : remplace l'ensemble. Sans effet pour un administrateur (il voit tout) ; « lecteur » : jamais PTZ ni export. */
    public function saveRights(Request $request, int $user): JsonResponse
    {
        $u = $this->target($request, $user);
        $d = $request->validate(['rights' => ['present', 'array', 'max:200'], 'rights.*.camera_id' => ['required', 'integer', 'exists:cameras,id', 'distinct'],
            'rights.*.view' => ['required', 'boolean'], 'rights.*.ptz' => ['required', 'boolean'], 'rights.*.export' => ['required', 'boolean']]);
        $rows = [];
        foreach ($d['rights'] as $r) {
            if (! $r['view'] && ! $r['ptz'] && ! $r['export']) {
                continue;
            }
            $viewer = $u->role === 'viewer';
            $rows[] = ['camera_id' => $r['camera_id'], 'user_id' => $u->id, 'can_view' => true, 'can_ptz' => ! $viewer && $r['ptz'], 'can_export' => ! $viewer && $r['export']];   // PTZ/export impliquent « voir »
        }
        DB::transaction(function () use ($u, $rows) {
            DB::table('camera_user')->where('user_id', $u->id)->delete();
            if ($rows) {
                DB::table('camera_user')->insert($rows);
            }
        });
        Audit::record('rights_changed', $request->user()->id, $request->user()->login, "compte {$u->login} : ".count($rows).' caméra(s)');

        return response()->json(['ok' => true, 'count' => count($rows)]);
    }

    public function setState(Request $request, int $user): JsonResponse
    {
        $u = $this->target($request, $user);
        $d = $request->validate(['disabled' => ['required', 'boolean']]);
        $u->forceFill(['disabled_at' => $d['disabled'] ? now() : null])->save();
        if ($d['disabled']) {
            Devices::revokeAll($u->id);
        }
        Audit::record($d['disabled'] ? 'user_disabled' : 'user_enabled', $request->user()->id, $request->user()->login, "compte {$u->login}");

        return response()->json(['ok' => true]);
    }

    public function revokeDevices(Request $request, int $user): JsonResponse
    {
        $u = $this->target($request, $user);
        $n = Devices::revokeAll($u->id);
        Audit::record('devices_revoked', $request->user()->id, $request->user()->login, "compte {$u->login} : $n appareil(s)");

        return response()->json(['ok' => true, 'revoked' => $n]);
    }

    public function saveDefault(Request $request): JsonResponse
    {
        $d = $request->validate(['default' => ['required', 'in:none,view']]);
        Settings::set('default_camera_access', $d['default']);
        Audit::record('default_access_changed', $request->user()->id, $request->user()->login, $d['default'] === 'view' ? 'toutes les caméras en lecture' : 'aucune caméra');

        return response()->json(['ok' => true]);
    }
}
