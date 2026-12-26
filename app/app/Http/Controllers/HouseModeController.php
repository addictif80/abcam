<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraSync;
use App\Support\HouseMode;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Mode Maison / Absent : bascule (administrateurs et utilisateurs), planning et profils par caméra (administrateurs). */
class HouseModeController extends Controller
{
    private function state(): array
    {
        return ['mode' => HouseMode::current(), 'auto' => HouseMode::auto(), 'scheduled' => HouseMode::scheduled(), 'has_schedule' => HouseMode::windows() !== []];
    }

    public function show(): JsonResponse
    {
        return response()->json($this->state())->header('Cache-Control', 'private, no-store');
    }

    public function set(Request $request): JsonResponse
    {
        $d = $request->validate(['mode' => ['required', 'in:home,away,auto']]);
        if ($d['mode'] === 'auto') {
            abort_if(HouseMode::windows() === [], 422, 'Aucun planning défini : réglez-le d\'abord (écran Modes).');
            $changed = HouseMode::set(HouseMode::scheduled(), true);
        } else {
            $changed = HouseMode::set($d['mode'], false);
        }
        Audit::record('house_mode_set', $request->user()->id, $request->user()->login, $d['mode'].($changed ? '' : ' (inchangé)'));
        $sync = $changed ? CameraSync::push() : ['ok' => true];

        return response()->json($this->state() + ['sync' => $sync['ok']]);
    }

    public function page()
    {
        $cams = Camera::orderBy('id')->get()->map(fn (Camera $c) => [
            'id' => $c->id, 'name' => $c->name, 'base' => ['record' => $c->record_mode, 'detect' => (bool) ($c->detect['enabled'] ?? false)],
            'home' => HouseMode::profile($c, HouseMode::HOME), 'away' => HouseMode::profile($c, HouseMode::AWAY),
        ])->values();

        return view('modes', ['cameras' => $cams, 'windows' => HouseMode::windows(), 'state' => $this->state(), 'tz' => config('nvr.timezone')]);
    }

    public function savePlanning(Request $request): JsonResponse
    {
        $d = $request->validate([
            'windows' => ['present', 'array', 'max:14'], 'windows.*.days' => ['required', 'array', 'min:1', 'max:7'], 'windows.*.days.*' => ['integer', 'between:1,7'],
            'windows.*.from' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'], 'windows.*.to' => ['required', 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/', 'different:windows.*.from'],
        ]);
        $w = array_map(fn ($x) => ['days' => array_values(array_unique(array_map('intval', $x['days']))), 'from' => $x['from'], 'to' => $x['to']], $d['windows']);
        Settings::set('house_mode_schedule', json_encode($w));
        $changed = false;
        if (HouseMode::auto()) {
            $changed = $w === [] ? HouseMode::set(HouseMode::HOME, false) : HouseMode::set(HouseMode::scheduled());
            if ($w === []) {
                Settings::set('house_mode_auto', '0');           // plus de planning : retour au choix manuel
            }
        }
        Audit::record('house_mode_schedule', $request->user()->id, $request->user()->login, count($w).' plage(s) « Absent »');
        $sync = $changed ? CameraSync::push() : ['ok' => true];

        return response()->json($this->state() + ['sync' => $sync['ok']]);
    }

    public function saveCamera(Request $request, Camera $camera): JsonResponse
    {
        $rules = [];
        foreach (['home', 'away'] as $m) {
            $rules[$m] = ['required', 'array'];
            $rules["$m.record"] = ['nullable', 'in:'.implode(',', HouseMode::RECORD)];
            foreach (['detect', 'patrol', 'notify'] as $k) {
                $rules["$m.$k"] = ['nullable', 'boolean'];
            }
        }
        $d = $request->validate($rules);
        $profiles = [];
        foreach (['home', 'away'] as $m) {
            $p = $d[$m];
            $detectOn = ($p['detect'] ?? null) ?? (bool) ($camera->detect['enabled'] ?? false);
            if (($p['record'] ?? null) === 'event' && ! $detectOn) {
                return response()->json(['message' => 'Pour « sur événement » dans le mode '.($m === 'home' ? 'Maison' : 'Absent').', la détection de mouvement doit être active dans ce mode.'], 422);
            }
            $profiles[$m] = ['record' => $p['record'] ?? null, 'detect' => array_key_exists('detect', $p) ? $p['detect'] : null, 'patrol' => $p['patrol'] ?? null, 'notify' => $p['notify'] ?? null];
        }
        $camera->forceFill(['mode_profiles' => $profiles])->save();
        Audit::record('house_profile_changed', $request->user()->id, $request->user()->login, "caméra {$camera->id}");
        $sync = CameraSync::push();

        return response()->json(['ok' => true, 'sync' => $sync['ok']]);
    }
}
