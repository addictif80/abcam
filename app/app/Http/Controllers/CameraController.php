<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraSync;
use App\Support\CoreClient;
use App\Support\CoreUnavailable;
use App\Support\Net;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Gestion des caméras : réservée aux administrateurs (middleware role:admin). Aucun identifiant n'est jamais renvoyé. */
class CameraController extends Controller
{
    /** Chemin de flux RTSP : jamais de « .. » ni de caractère de contrôle. */
    private const PATH = ['nullable', 'regex:/^[A-Za-z0-9_.\/-]{1,64}$/', 'not_regex:/\.\./'];

    public function __construct(private readonly CoreClient $core)
    {
    }

    public function index()
    {
        return view('cameras.index', ['cameras' => Camera::orderBy('id')->get(['id', 'name', 'ip', 'mac', 'model', 'enabled', 'status', 'record_mode', 'record_audio', 'record_schedule', 'detect', 'pre_roll_s', 'post_roll_s']), 'subnets' => $this->subnets()]);
    }

    public function scanStart(): JsonResponse
    {
        return $this->relay(fn () => $this->core->post('/scan', ['subnets' => $this->subnets()]));
    }

    public function scanGet(string $id): JsonResponse
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/', $id) === 1, 404);
        [$code, $data] = $this->safe(fn () => $this->core->get('/scan/'.$id));
        if ($code === 200 && isset($data['results'])) {
            $data['results'] = $this->annotate($data['results']);
        }

        return response()->json($data, $code);
    }

    public function probe(Request $request): JsonResponse
    {
        $d = $request->validate([
            'ip' => ['required', 'ip:ipv4'], 'username' => ['required', 'string', 'max:64'], 'password' => ['required', 'string', 'max:128'],
            'rtsp_port' => ['nullable', 'integer', 'between:1,65535'], 'onvif_port' => ['nullable', 'integer', 'between:1,65535'],
            'main_path' => self::PATH, 'sub_path' => self::PATH,
        ]);
        $this->assertAllowedIp($d['ip']);

        return $this->relay(fn () => $this->core->post('/probe', array_filter($d, fn ($v) => $v !== null), 30));
    }

    public function snapshot(Request $request)
    {
        $d = $request->validate([
            'ip' => ['required', 'ip:ipv4'], 'username' => ['required', 'string', 'max:64'], 'password' => ['required', 'string', 'max:128'],
            'rtsp_port' => ['nullable', 'integer', 'between:1,65535'], 'path' => self::PATH,
        ]);
        $this->assertAllowedIp($d['ip']);
        [$code, $res] = $this->safe(fn () => $this->core->post('/snapshot', array_filter($d, fn ($v) => $v !== null), 40));
        if ($code !== 200 || empty($res['jpeg_b64'])) {
            return response()->json(['error' => $res['error'] ?? 'Aperçu indisponible.'], $code === 200 ? 502 : $code);
        }

        return response(base64_decode($res['jpeg_b64'], true) ?: '', 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    /** Ajout (en lot ou manuel) : chaque élément est validé et traité séparément, le résultat est détaillé par caméra. */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['items' => ['required', 'array', 'min:1', 'max:32']]);
        $results = [];
        foreach ((array) $request->input('items') as $i => $item) {
            $v = Validator::make(is_array($item) ? $item : [], [
                'name' => ['required', 'string', 'max:80'], 'ip' => ['required', 'ip:ipv4'],
                'mac' => ['nullable', 'regex:/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i'], 'model' => ['nullable', 'string', 'max:80'],
                'username' => ['required', 'string', 'max:64'], 'password' => ['required', 'string', 'max:128'],
                'rtsp_port' => ['nullable', 'integer', 'between:1,65535'], 'onvif_port' => ['nullable', 'integer', 'between:1,65535'],
                'stream_main_path' => self::PATH, 'stream_sub_path' => self::PATH,
            ]);
            if ($v->fails()) {
                $results[] = ['ip' => $item['ip'] ?? null, 'ok' => false, 'error' => $v->errors()->first()];

                continue;
            }
            $d = $v->validated();
            if (! $this->ipAllowed($d['ip'])) {
                $results[] = ['ip' => $d['ip'], 'ok' => false, 'error' => 'Adresse hors des sous-réseaux autorisés.'];

                continue;
            }
            $mac = isset($d['mac']) ? strtolower($d['mac']) : null;
            if (Camera::where('ip', $d['ip'])->exists() || ($mac && Camera::where('mac', $mac)->exists())) {
                $results[] = ['ip' => $d['ip'], 'ok' => false, 'error' => 'Caméra déjà ajoutée.'];

                continue;
            }
            $cam = DB::transaction(function () use ($d, $mac) {
                $c = Camera::create([
                    'name' => trim($d['name']), 'ip' => $d['ip'], 'mac' => $mac, 'model' => $d['model'] ?? null,
                    'rtsp_port' => $d['rtsp_port'] ?? 554, 'onvif_port' => $d['onvif_port'] ?? 2020,
                    'stream_main_path' => $d['stream_main_path'] ?? 'stream1', 'stream_sub_path' => $d['stream_sub_path'] ?? 'stream2',
                    'credentials' => 'pending',
                ]);
                $c->setCredentials($d['username'], $d['password']);

                return $c;
            });
            Audit::record('camera_added', $request->user()->id, $request->user()->login, $cam->ip);
            $results[] = ['ip' => $cam->ip, 'ok' => true, 'id' => $cam->id];
        }
        $sync = CameraSync::push($this->core);

        return response()->json(['results' => $results, 'sync' => $sync['ok'] ? 'ok' : 'différée'], 200);
    }

    public function destroy(Request $request, Camera $camera): JsonResponse
    {
        Audit::record('camera_removed', $request->user()->id, $request->user()->login, $camera->ip);
        $camera->delete();
        CameraSync::push($this->core);

        return response()->json(['ok' => true]);
    }

    /** Suivi d'un changement d'IP (la MAC reste la même) : confirmé par l'administrateur. */
    public function updateIp(Request $request, Camera $camera): JsonResponse
    {
        $d = $request->validate(['ip' => ['required', 'ip:ipv4']]);
        $this->assertAllowedIp($d['ip']);
        abort_if(Camera::where('ip', $d['ip'])->where('id', '!=', $camera->id)->exists(), 422, 'Adresse déjà utilisée.');
        $old = $camera->ip;
        $camera->update(['ip' => $d['ip']]);
        Audit::record('camera_ip_changed', $request->user()->id, $request->user()->login, "$old -> {$d['ip']}");
        CameraSync::push($this->core);

        return response()->json(['ok' => true]);
    }

    // --- aides ----------------------------------------------------------------------------------------------------
    /** @return list<string> */
    private function subnets(): array
    {
        return json_decode((string) Settings::get('scan_subnets', '[]'), true) ?: [];
    }

    private function ipAllowed(string $ip): bool
    {
        foreach ($this->subnets() as $s) {
            if (Net::inCidr($ip, $s)) {
                return true;
            }
        }

        return false;
    }

    private function assertAllowedIp(string $ip): void
    {
        abort_unless($this->ipAllowed($ip), 422, 'Adresse hors des sous-réseaux autorisés.');
    }

    /** @return array{0:int,1:array} */
    private function safe(callable $fn): array
    {
        try {
            return $fn();
        } catch (CoreUnavailable) {
            return [503, ['error' => 'Le service de caméras (nvr-core) est injoignable.']];
        }
    }

    private function relay(callable $fn): JsonResponse
    {
        [$code, $data] = $this->safe($fn);

        return response()->json($data, $code);
    }

    private function annotate(array $results): array
    {
        $byMac = Camera::whereNotNull('mac')->pluck('id', 'mac')->all();
        $byIp = Camera::pluck('id', 'ip')->all();
        $ipOf = Camera::pluck('ip', 'id')->all();
        foreach ($results as &$r) {
            $r = array_intersect_key($r, array_flip(['ip', 'mac', 'onvif', 'onvif_port', 'rtsp', 'hint_model', 'hint_name']));
            $id = ($r['mac'] ?? null) ? ($byMac[$r['mac']] ?? null) : null;
            $r['already'] = $id !== null || isset($byIp[$r['ip']]);
            $r['camera_id'] = $id ?? ($byIp[$r['ip']] ?? null);
            $r['ip_changed'] = $id !== null && ($ipOf[$id] ?? null) !== $r['ip'];
        }

        return $results;
    }
}
