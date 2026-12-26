<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Auth\Devices;
use App\Support\Auth\RecoveryCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** « Mon compte » : appareils (connexion persistante / de confiance) et codes de récupération. */
class AccountController extends Controller
{
    public function show(Request $request)
    {
        $u = $request->user();
        $current = Devices::current($request);
        $devices = Devices::listFor($u)->map(fn ($d) => [
            'id' => $d->id, 'label' => $d->label, 'ip' => $d->ip, 'last' => $d->last_used_at, 'persist' => $d->persist_until !== null && $d->persist_until > now('UTC')->format('Y-m-d H:i:s'),
            'trusted' => $d->trusted_until !== null && $d->trusted_until > now('UTC')->format('Y-m-d H:i:s'), 'current' => $current && $current->id === $d->id,
        ])->all();

        return view('account', [
            'devices' => $devices, 'codes' => $request->session()->get('recovery_codes'), 'remaining' => RecoveryCodes::remaining($u),
            'isLdap' => $u->source === 'ldap', 'tz' => config('nvr.timezone'),
        ]);
    }

    public function regenerateCodes(Request $request)
    {
        abort_unless($request->user()->source === 'ldap', 404);
        $codes = RecoveryCodes::regenerate($request->user());
        Audit::record('recovery_codes_regenerated', $request->user()->id, $request->user()->login);

        return redirect('/compte')->with('recovery_codes', $codes);
    }

    public function revokeDevice(Request $request, int $device): JsonResponse
    {
        $ok = Devices::revoke($device, $request->user()->id);
        if ($ok) {
            Audit::record('device_revoked', $request->user()->id, $request->user()->login, "appareil $device");
        }
        abort_unless($ok, 404);

        return response()->json(['ok' => true]);
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $cur = Devices::current($request);
        $n = \Illuminate\Support\Facades\DB::table('user_devices')->where('user_id', $request->user()->id)->whereNull('revoked_at')
            ->when($cur, fn ($q) => $q->where('id', '!=', $cur->id))->update(['revoked_at' => now('UTC')->format('Y-m-d H:i:s')]);
        Audit::record('devices_revoked', $request->user()->id, $request->user()->login, "$n appareil(s)");

        return response()->json(['ok' => true, 'revoked' => $n]);
    }
}
