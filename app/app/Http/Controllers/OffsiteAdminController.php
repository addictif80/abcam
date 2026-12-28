<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\CameraSync;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use App\Support\Offsite;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Copie hors site : RÉSERVÉ au super-administrateur et à une connexion récente. Le mot de passe du partage et la clé ne sont jamais renvoyés (sauf la clé, sur demande explicite, journalisée). */
class OffsiteAdminController extends Controller
{
    public function __construct(private readonly CoreClient $core)
    {
    }

    public function page()
    {
        return view('admin.offsite', ['cfg' => Offsite::view(), 'tz' => config('nvr.timezone')]);
    }

    public function state(): JsonResponse
    {
        return response()->json(['cfg' => Offsite::view(), 'status' => Offsite::state('status'), 'verify' => Offsite::state('verify'), 'restore' => Offsite::state('restore'),
            'integrity' => Offsite::state('integrity'), 'alerts' => Offsite::alerts()])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string,mixed> identifiants saisis, ou ceux déjà enregistrés pour le mot de passe laissé vide */
    private function creds(Request $request, bool $needShare = false): array
    {
        $d = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9._:\-\[\]]+$/'], 'port' => ['nullable', 'integer', 'between:1,65535'], 'user' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1f\\\\\/]+$/'],
            'password' => ['nullable', 'string', 'max:200'], 'share' => [$needShare ? 'required' : 'nullable', 'string', 'max:80', 'regex:/^[^\x00-\x1f\\\\\/:*?"<>|]+$/'],
            'path' => ['nullable', 'string', 'max:400'], 'folder' => ['nullable', 'string', 'max:400'],
        ]);
        $pw = (string) ($d['password'] ?? '');
        if ($pw === '' && Settings::has('offsite_password') && ($d['host'] === Settings::get('offsite_host')) && ($d['user'] === Settings::get('offsite_user'))) {
            $pw = (string) Settings::get('offsite_password');                       // mot de passe déjà enregistré : réutilisable seulement pour le MÊME serveur et le MÊME compte
        }
        abort_if($pw === '', 422, 'Mot de passe requis.');

        return ['host' => $d['host'], 'port' => (int) ($d['port'] ?? 445), 'user' => $d['user'], 'password' => $pw, 'share' => $d['share'] ?? '', 'path' => $d['path'] ?? '', 'folder' => $d['folder'] ?? ''];
    }

    private function browse(Request $request, string $action, bool $needShare): JsonResponse
    {
        $body = $this->creds($request, $needShare);
        try {
            [$code, $r] = $this->core->post('/offsite/'.$action, $body, 40);
        } catch (CoreUnavailable) {
            return response()->json(['ok' => false, 'message' => 'Le service nvr-core est injoignable.'], 503);
        }
        if ($code !== 200 || empty($r['ok'])) {
            $detail = preg_replace('/[^A-Za-z0-9_ ().:x-]/', '', (string) ($r['detail'] ?? '')) ?? '';

            return response()->json(['ok' => false, 'code' => $r['code'] ?? 'protocol', 'detail' => substr($detail, 0, 80),
                'message' => (Offsite::CODES[$r['code'] ?? 'protocol'] ?? Offsite::CODES['protocol']).($detail !== '' ? ' (détail technique : '.substr($detail, 0, 80).')' : '')]);
        }

        return response()->json(['ok' => true, 'data' => $r['data']])->header('Cache-Control', 'private, no-store');
    }

    public function shares(Request $request): JsonResponse
    {
        return $this->browse($request, 'shares', false);
    }

    public function folders(Request $request): JsonResponse
    {
        return $this->browse($request, 'folders', true);
    }

    public function mkdir(Request $request): JsonResponse
    {
        $request->validate(['path' => ['required', 'string', 'max:400']]);
        Audit::record('offsite_mkdir', $request->user()->id, $request->user()->login, (string) $request->input('share'));

        return $this->browse($request, 'mkdir', true);
    }

    public function test(Request $request): JsonResponse
    {
        return $this->browse($request, 'test', true);
    }

    /** Enregistre la destination (après essai réussi côté navigateur), génère la clé la première fois et l'active. */
    public function save(Request $request): JsonResponse
    {
        $c = $this->creds($request, true);
        $d = $request->validate(['kbps' => ['nullable', 'integer', 'between:0,10000000']]);
        $newKey = null;
        if (! Settings::has('offsite_key')) {
            try {
                [$code, $r] = $this->core->post('/offsite/newkey', []);
            } catch (CoreUnavailable) {
                return response()->json(['message' => 'Le service nvr-core est injoignable.'], 503);
            }
            abort_unless($code === 200 && is_string($r['key'] ?? null), 502, 'Génération de la clé impossible.');
            $newKey = $r['key'];
            Settings::set('offsite_key', $newKey, true);
        }
        Settings::set('offsite_host', $c['host']);
        Settings::set('offsite_port', (string) $c['port']);
        Settings::set('offsite_user', $c['user']);
        Settings::set('offsite_password', $c['password'], true);
        Settings::set('offsite_share', $c['share']);
        Settings::set('offsite_folder', trim(str_replace('\\', '/', $c['folder'] ?: $c['path']), '/'));
        Settings::set('offsite_kbps', (string) ($d['kbps'] ?? 0));
        Settings::set('offsite_enabled', '1');
        Audit::record('offsite_enabled', $request->user()->id, $request->user()->login, $c['host'].'/'.$c['share']);
        CameraSync::push();

        return response()->json(['ok' => true, 'new_key' => $newKey])->header('Cache-Control', 'private, no-store');
    }

    public function disable(Request $request): JsonResponse
    {
        Settings::set('offsite_enabled', '0');
        Audit::record('offsite_disabled', $request->user()->id, $request->user()->login, '');
        CameraSync::push();

        return response()->json(['ok' => true]);
    }

    /** Affiche la clé (indispensable à la restauration si la machine est perdue) : connexion récente exigée par le middleware, action journalisée. */
    public function key(Request $request): JsonResponse
    {
        abort_unless(Settings::has('offsite_key'), 404);
        Audit::record('offsite_key_shown', $request->user()->id, $request->user()->login, '');

        return response()->json(['key' => Settings::get('offsite_key')])->header('Cache-Control', 'private, no-store');
    }

    public function action(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['verify', 'restore-test', 'retry'], true), 404);
        if (! Offsite::enabled()) {
            return response()->json(['message' => Offsite::CODES['config']], 409);
        }
        try {
            [$code] = $this->core->post('/offsite/'.$action, []);
        } catch (CoreUnavailable) {
            return response()->json(['message' => 'Le service nvr-core est injoignable.'], 503);
        }
        Audit::record('offsite_'.str_replace('-', '_', $action), $request->user()->id, $request->user()->login, '');

        return response()->json(['ok' => $code < 300, 'message' => $code < 300 ? 'Lancé : le résultat apparaîtra ici dans quelques instants.' : 'Refusé par le service.'], $code < 300 ? 200 : 409);
    }
}
