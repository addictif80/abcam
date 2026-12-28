<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Display;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Écrans d'affichage : RÉSERVÉ au super-administrateur et à une connexion récente (un écran appairé voit les caméras choisies SANS compte, jusqu'à révocation). */
class DisplayAdminController extends Controller
{
    public function page()
    {
        return view('admin.displays', ['cameras' => Camera::orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(), 'sizes' => Display::SIZES, 'rotates' => Display::ROTATE]);
    }

    public function state(): JsonResponse
    {
        $now = now('UTC')->getTimestamp();
        $rows = DB::table('displays')->orderBy('id')->get()->map(fn ($d) => [
            'id' => (int) $d->id, 'name' => $d->name, 'camera_ids' => array_map('intval', json_decode((string) $d->camera_ids, true) ?: []), 'config' => Display::config(json_decode((string) $d->config, true)),
            'networks' => (string) ($d->networks ?? ''), 'last_seen_at' => $d->last_seen_at, 'last_ip' => $d->last_ip, 'last_ua' => $d->last_ua, 'revoked' => $d->revoked_at !== null,
            'online' => $d->revoked_at === null && $d->last_seen_at && $now - \Carbon\CarbonImmutable::parse($d->last_seen_at, 'UTC')->getTimestamp() < 150,
        ])->values();

        return response()->json(['displays' => $rows])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string,mixed> */
    private function rules(): array
    {
        return ['name' => ['required', 'string', 'min:1', 'max:60', 'regex:/^[^\x00-\x1f<>]+$/u'], 'camera_ids' => ['required', 'array', 'min:1', 'max:32'], 'camera_ids.*' => ['integer', Rule::exists('cameras', 'id')],
            'size' => ['required', Rule::in(Display::SIZES)], 'rotate_s' => ['required', 'integer', Rule::in(Display::ROTATE)], 'allow_main' => ['required', 'boolean'], 'clock' => ['required', 'boolean'], 'names' => ['required', 'boolean'],
            'networks' => ['nullable', 'string', 'max:200']];
    }

    /** @return string|null liste CIDR nettoyée, ou null si vide ; 422 si une entrée n'est pas une adresse ou un réseau valide */
    private function networks(?string $raw): ?string
    {
        $list = array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
        foreach ($list as $n) {
            [$addr, $mask] = array_pad(explode('/', $n, 2), 2, null);
            $bin = preg_match('#^[0-9a-fA-F:.]+$#', (string) $addr) === 1 ? @inet_pton((string) $addr) : false;
            $max = $bin === false ? 0 : strlen($bin) * 8;
            abort_unless($bin !== false && ($mask === null || (ctype_digit($mask) && (int) $mask >= 0 && (int) $mask <= $max)), 422, 'Réseau invalide : '.mb_substr($n, 0, 40));
        }

        return $list === [] ? null : implode(',', array_slice($list, 0, 5));
    }

    private function payload(array $d): array
    {
        return ['name' => trim($d['name']), 'camera_ids' => json_encode(array_values(array_unique(array_map('intval', $d['camera_ids'])))),
            'config' => json_encode(Display::config(['size' => $d['size'], 'rotate_s' => $d['rotate_s'], 'allow_main' => $d['allow_main'], 'clock' => $d['clock'], 'names' => $d['names']])), 'networks' => $this->networks($d['networks'] ?? null)];
    }

    /** Associe l'écran qui affiche ce code. `replace_id` : réassocie un écran existant (nouveau jeton, l'ancien cesse de fonctionner). */
    public function associate(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules() + ['code' => ['required', 'string', 'max:20'], 'replace_id' => ['nullable', 'integer']]);
        Display::purgeExpired();
        $code = Display::normalizeCode($d['code']);
        $p = strlen($code) === 8 ? DB::table('display_pairings')->where('code', $code)->whereNull('display_id')->first() : null;
        if (! $p) {
            return response()->json(['message' => 'Code inconnu ou expiré : relancez l\'affichage du code sur l\'écran.'], 422);
        }
        [$token, $hash] = Display::mint();
        $row = $this->payload($d) + ['token_hash' => $hash, 'updated_at' => now(), 'revoked_at' => null, 'last_seen_at' => null];
        DB::transaction(function () use ($d, $row, $request, $p, $token, &$id) {
            if (! empty($d['replace_id']) && DB::table('displays')->where('id', $d['replace_id'])->exists()) {
                $id = (int) $d['replace_id'];
                DB::table('displays')->where('id', $id)->update($row);
            } else {
                $id = (int) DB::table('displays')->insertGetId($row + ['created_by' => $request->user()->id, 'created_at' => now()]);
            }
            DB::table('display_pairings')->where('id', $p->id)->update(['display_id' => $id, 'token_enc' => Crypto::fromConfig()->encrypt($token, 'display.pairing.'.$p->id)]);
        });
        Audit::record('display_paired', $request->user()->id, $request->user()->login, "écran {$id} « ".mb_substr(trim($d['name']), 0, 40).' »'.(! empty($d['replace_id']) ? ' (réassocié)' : ''));

        return response()->json(['ok' => true, 'id' => $id]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('displays')->where('id', $id)->exists(), 404);
        $d = $request->validate($this->rules());
        DB::table('displays')->where('id', $id)->update($this->payload($d) + ['updated_at' => now()]);
        Audit::record('display_updated', $request->user()->id, $request->user()->login, "écran {$id}");

        return response()->json(['ok' => true]);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('displays')->where('id', $id)->exists(), 404);
        DB::table('displays')->where('id', $id)->update(['revoked_at' => now('UTC'), 'token_hash' => hash('sha256', random_bytes(32)), 'updated_at' => now()]);   // jeton détruit : même « réactivé » il ne revient pas
        Audit::record('display_revoked', $request->user()->id, $request->user()->login, "écran {$id}");

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        DB::table('displays')->where('id', $id)->delete();
        Audit::record('display_deleted', $request->user()->id, $request->user()->login, "écran {$id}");

        return response()->json(['ok' => true]);
    }
}
