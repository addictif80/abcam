<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use App\Support\Directory\DirectoryRefused;
use App\Support\Directory\DirectoryUnavailable;
use App\Support\Directory\LdapConfig;
use App\Support\CoreClient;
use App\Support\Directory\CoreDirectory;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailUnavailable;
use App\Support\Mail\SmtpConfig;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Annuaire LDAP, SMTP et politique de connexion. RÉSERVÉ au super-administrateur (compte local) : voir RequireSuperAdmin. Les mots de passe ne sont jamais renvoyés. */
class AccessAdminController extends Controller
{
    public function page()
    {
        return view('admin.access', [
            'ldap' => LdapConfig::forDisplay(), 'smtp' => SmtpConfig::forDisplay(),
            'twofa' => Settings::get('auth_ldap_2fa', '1') === '1',
        ]);
    }

    private function ldapInput(Request $r): array
    {
        $in = $r->only(['host', 'port', 'security', 'base_dn', 'bind_dn', 'bind_password', 'user_base', 'user_filter', 'group_base', 'group_admin', 'group_user', 'group_viewer', 'attr_mail', 'attr_name']);
        $in['tls_verify'] = $r->boolean('tls_verify', true) ? '1' : '0';
        $in['enabled'] = $r->boolean('enabled') ? '1' : '0';
        foreach ($in as $k => $v) {
            $in[$k] = is_string($v) ? trim($v) : (is_scalar($v) ? (string) $v : '');
        }
        foreach (LdapConfig::DEFAULTS as $k => $d) {
            $in[$k] = ($in[$k] ?? '') !== '' ? $in[$k] : (in_array($k, ['user_base', 'group_base', 'host', 'base_dn', 'bind_dn'], true) ? '' : $d);
        }

        return $in;
    }

    public function saveLdap(Request $request): JsonResponse
    {
        $in = $this->ldapInput($request);
        if ($errors = LdapConfig::validate($in)) {
            return response()->json(['errors' => $errors], 422);
        }
        foreach (LdapConfig::DEFAULTS as $k => $_) {
            Settings::set('ldap_'.$k, $in[$k]);
        }
        $pw = (string) $request->input('bind_password', '');
        if ($pw !== '') {
            abort_if(strlen($pw) > 500 || str_contains($pw, "\0"), 422);
            Settings::set('ldap_bind_password', $pw, true);
        }
        Audit::record('ldap_settings_changed', $request->user()->id, $request->user()->login,
            ($in['enabled'] === '1' ? 'activé' : 'désactivé').', '.$in['security'].', certificat '.($in['tls_verify'] === '1' ? 'vérifié' : 'NON vérifié'));

        return response()->json(['ok' => true]);
    }

    /** Teste les valeurs saisies (même non enregistrées) : connexion TLS, compte de service, base, groupes. */
    public function testLdap(Request $request): JsonResponse
    {
        $in = $this->ldapInput($request);
        if ($errors = LdapConfig::validate($in)) {
            return response()->json(['ok' => false, 'errors' => $errors], 422);
        }
        try {
            $steps = (new CoreDirectory(app(CoreClient::class), LdapConfig::fromInput($in)))->selfTest();
        } catch (DirectoryUnavailable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }
        Audit::record('ldap_test', $request->user()->id, $request->user()->login, 'connexion');

        return response()->json(['ok' => true, 'steps' => $steps]);
    }

    /** Essaie une VRAIE connexion d'un utilisateur de l'annuaire (rôle, groupes, e-mail lus) sans ouvrir de session ; le mot de passe n'est ni conservé ni journalisé. */
    public function testLdapLogin(Request $request): JsonResponse
    {
        $d = $request->validate(['test_login' => ['required', 'string', 'max:64'], 'test_password' => ['required', 'string', 'max:1000']]);
        $in = $this->ldapInput($request);
        if ($errors = LdapConfig::validate($in)) {
            return response()->json(['ok' => false, 'errors' => $errors], 422);
        }
        try {
            $id = (new CoreDirectory(app(CoreClient::class), LdapConfig::fromInput($in)))->authenticate($d['test_login'], $d['test_password']);
        } catch (DirectoryRefused) {
            return response()->json(['ok' => false, 'error' => 'Refusé : mot de passe incorrect, identifiant inconnu, ou la personne n\'est dans aucun des trois groupes.']);
        } catch (DirectoryUnavailable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }
        Audit::record('ldap_test', $request->user()->id, $request->user()->login, 'connexion de '.mb_substr($id->login, 0, 64));

        return response()->json(['ok' => true, 'login' => $id->login, 'name' => $id->name, 'email' => $id->email, 'role' => $id->role, 'groups' => $id->groups]);
    }

    private function smtpInput(Request $r): array
    {
        $in = $r->only(['host', 'port', 'security', 'username', 'password', 'from', 'from_name']);
        $in['tls_verify'] = $r->boolean('tls_verify', true) ? '1' : '0';
        foreach ($in as $k => $v) {
            $in[$k] = is_string($v) ? trim($v) : (is_scalar($v) ? (string) $v : '');
        }
        $in['from_name'] = ($in['from_name'] ?? '') !== '' ? $in['from_name'] : 'NVR';

        return $in;
    }

    public function saveSmtp(Request $request): JsonResponse
    {
        $in = $this->smtpInput($request);
        if ($errors = SmtpConfig::validate($in)) {
            return response()->json(['errors' => $errors], 422);
        }
        foreach (SmtpConfig::DEFAULTS as $k => $_) {
            Settings::set('smtp_'.$k, $in[$k]);
        }
        $pw = (string) $request->input('password', '');
        if ($pw !== '') {
            abort_if(strlen($pw) > 500 || str_contains($pw, "\0"), 422);
            Settings::set('smtp_password', $pw, true);
        }
        Audit::record('smtp_settings_changed', $request->user()->id, $request->user()->login, $in['security'].', certificat '.($in['tls_verify'] === '1' ? 'vérifié' : 'NON vérifié'));

        return response()->json(['ok' => true]);
    }

    /** Envoie un message de test à l'adresse saisie, avec les valeurs du formulaire (même non enregistrées). */
    public function testSmtp(Request $request): JsonResponse
    {
        $to = $request->validate(['to' => ['required', 'email', 'max:190']])['to'];
        $in = $this->smtpInput($request);
        if ($errors = SmtpConfig::validate($in)) {
            return response()->json(['ok' => false, 'errors' => $errors], 422);
        }
        try {
            (new MailSender(SmtpConfig::fromInput($in)))->send($to, 'Test du SMTP', "Ce message confirme que l'envoi d'e-mails fonctionne.\n");
        } catch (MailUnavailable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }
        Audit::record('smtp_test', $request->user()->id, $request->user()->login);

        return response()->json(['ok' => true]);
    }

    public function savePolicy(Request $request): JsonResponse
    {
        $d = $request->validate(['ldap_2fa' => ['required', 'boolean']]);
        Settings::set('auth_ldap_2fa', $d['ldap_2fa'] ? '1' : '0');
        Audit::record('auth_policy_changed', $request->user()->id, $request->user()->login, 'e-mail de confirmation pour les comptes de l\'annuaire : '.($d['ldap_2fa'] ? 'oui' : 'NON'));

        return response()->json(['ok' => true]);
    }
}
