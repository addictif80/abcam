<?php

namespace App\Http\Controllers;

use App\Support\Crypto;
use App\Support\Net;
use App\Support\Settings;
use App\Support\Setup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SetupController extends Controller
{
    public function show(Request $request)
    {
        return view('setup.index', ['unlocked' => (bool) $request->session()->get('setup_unlocked')]);
    }

    public function unlock(Request $request)
    {
        $request->validate(['token' => ['required', 'string', 'max:200']]);
        if (! Setup::checkToken((string) $request->input('token'))) {
            \App\Support\Security::failure('setup_token_failed');

            return back()->withErrors(['token' => 'Jeton invalide.']);
        }
        $request->session()->regenerate();
        $request->session()->put('setup_unlocked', true);

        return redirect('/installation');
    }

    public function finish(Request $request)
    {
        abort_unless($request->session()->get('setup_unlocked'), 403);

        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'],
            'trusted_proxies' => ['required', 'string', 'max:500'],
            'scan_subnets' => ['required', 'string', 'max:500'],
        ], ['domain.regex' => 'Nom de domaine invalide.']);

        $proxies = $this->lines($data['trusted_proxies']);
        foreach ($proxies as $p) {
            if (filter_var($p, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false && ! Net::validCidr($p)) {
                return back()->withInput()->withErrors(['trusted_proxies' => "« $p » n'est pas une IP ou un CIDR valide."]);
            }
        }
        $subnets = $this->lines($data['scan_subnets']);
        foreach ($subnets as $s) {
            if (! Net::isAllowedScanSubnet($s)) {
                return back()->withInput()->withErrors(['scan_subnets' => "« $s » : seuls des sous-réseaux privés (10/8, 172.16/12, 192.168/16) d'au plus /16 sont autorisés."]);
            }
        }

        // Ordre : tout ce qui peut échouer d'abord, le drapeau « installation terminée » en dernier,
        // pour qu'un échec laisse l'assistant utilisable au lieu d'un état à moitié fini.
        Crypto::fromConfig()->ensureKey();
        $this->requestApply($data['domain'], $proxies, $subnets);
        DB::transaction(function () use ($data, $proxies, $subnets) {
            Settings::set('domain', strtolower($data['domain']));
            Settings::set('trusted_proxies', json_encode(array_values($proxies)));
            Settings::set('scan_subnets', json_encode(array_values($subnets)));
            Settings::set('setup_done', '1');
        });
        Setup::burnToken();
        $request->session()->invalidate();

        return redirect('/');
    }

    /** Dépose la demande pour l'assistant root (nvr-apply), qui la revalide entièrement. */
    private function requestApply(string $domain, array $proxies, array $subnets): void
    {
        $dir = (string) config('nvr.pending_dir');
        if (! is_dir($dir)) {
            return; // hors installation réelle (tests, développement)
        }
        $file = $dir.'/apply.json';
        file_put_contents($file.'.tmp', json_encode(['domain' => strtolower($domain), 'trusted_proxies' => $proxies, 'scan_subnets' => $subnets]), LOCK_EX);
        rename($file.'.tmp', $file);
    }

    /** @return list<string> */
    private function lines(string $raw): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $raw) ?: []))));
    }
}
