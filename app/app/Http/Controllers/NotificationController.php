<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use App\Support\Push\Prefs;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** « Notifications » : appareils, préférences par caméra et type, heures calmes, pause, image (option). */
class NotificationController extends Controller
{
    public function page(Request $request)
    {
        $u = $request->user();
        $cams = Camera::whereIn('id', CameraAccess::visibleIds($u))->orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values();
        $prefs = Prefs::for($u);
        $devices = DB::table('push_subscriptions')->where('user_id', $u->id)->orderByDesc('id')->get(['id', 'label', 'created_at', 'last_success_at', 'failures'])
            ->map(fn ($d) => ['id' => $d->id, 'label' => $d->label, 'created' => $d->created_at, 'last' => $d->last_success_at, 'failing' => $d->failures >= 3])->all();
        $log = DB::table('notification_log')->where('user_id', $u->id)->orderByDesc('id')->limit(15)->get(['created_at', 'kind', 'outcome', 'camera_id'])
            ->map(fn ($l) => ['at' => $l->created_at, 'kind' => $l->kind, 'outcome' => $l->outcome, 'camera' => $cams->firstWhere('id', $l->camera_id)['name'] ?? null])->all();

        return view('notifications', ['cameras' => $cams, 'prefs' => $prefs, 'types' => Prefs::TYPES, 'devices' => $devices, 'log' => $log, 'tz' => config('nvr.timezone')]);
    }

    public function save(Request $request): JsonResponse
    {
        $d = $request->validate([
            'enabled' => ['required', 'boolean'], 'with_image' => ['required', 'boolean'], 'hide_names' => ['nullable', 'boolean'],
            'quiet_start' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'], 'quiet_end' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'rules' => ['present', 'array', 'max:200'], 'rules.*' => ['array', 'max:10'], 'rules.*.*' => ['in:'.implode(',', array_keys(Prefs::TYPES))],
        ]);
        if (($d['quiet_start'] ?? null) xor ($d['quiet_end'] ?? null)) {
            return response()->json(['message' => 'Indiquez le début ET la fin des heures calmes (ou aucun des deux).'], 422);
        }
        $visible = CameraAccess::visibleIds($request->user());
        $rules = [];
        foreach ($d['rules'] as $cam => $types) {
            if (in_array((int) $cam, $visible, true)) {                        // jamais de règle pour une caméra que la personne ne voit pas
                $rules[(int) $cam] = array_values(array_unique($types));
            }
        }
        DB::table('notification_prefs')->updateOrInsert(['user_id' => $request->user()->id], ['enabled' => $d['enabled'], 'with_image' => $d['with_image'], 'hide_names' => (bool) ($d['hide_names'] ?? false),
            'quiet_start' => $d['quiet_start'] ?? null, 'quiet_end' => $d['quiet_end'] ?? null, 'rules' => json_encode($rules), 'updated_at' => now()]);
        Audit::record('notification_prefs', $request->user()->id, $request->user()->login, $d['with_image'] ? 'avec image' : 'sans image');

        return response()->json(['ok' => true]);
    }

    /** Pause temporaire : 1 h, 8 h, jusqu'à demain 7 h (heure locale) ou annulation. */
    public function pause(Request $request): JsonResponse
    {
        $d = $request->validate(['for' => ['required', 'in:1h,8h,tomorrow,cancel']]);
        $now = CarbonImmutable::now('UTC');
        $until = match ($d['for']) {
            '1h' => $now->addHour(), '8h' => $now->addHours(8),
            'tomorrow' => CarbonImmutable::now((string) config('nvr.timezone'))->addDay()->setTime(7, 0)->utc(), default => null,
        };
        DB::table('notification_prefs')->updateOrInsert(['user_id' => $request->user()->id], ['paused_until' => $until?->format('Y-m-d H:i:s'), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'until' => $until?->format('Y-m-d\TH:i:s\Z')]);
    }
}
