<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Models\User;
use App\Support\Audit;
use App\Support\Directory\Directory;
use App\Support\Directory\DirectoryAmbiguous;
use App\Support\Directory\DirectoryUnavailable;
use App\Support\Invitations;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailUnavailable;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Invitations par e-mail (administrateurs). Elles ne concernent que des comptes de l'annuaire LDAP qui EXISTENT déjà et dont l'adresse correspond exactement : l'annuaire n'est jamais modifié.
 * Seul un super-administrateur invite un compte administrateur ; un administrateur de l'annuaire invite des comptes non administrateurs.
 */
class InvitationAdminController extends Controller
{
    public function page(Request $request)
    {
        return view('admin.invitations', ['cameras' => Camera::orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(), 'super' => $request->user()->isSuperAdmin(),
            'required' => Invitations::required(), 'ttl' => Invitations::TTL_HOURS, 'mailOk' => app(MailSender::class)->configured(), 'dirOk' => app(Directory::class)->enabled()]);
    }

    public function list(): JsonResponse
    {
        $by = User::pluck('login', 'id');
        $cams = Camera::pluck('name', 'id');
        $rows = DB::table('invitations')->orderByDesc('id')->limit(100)->get()->map(function ($i) use ($by, $cams) {
            $iso = fn ($v) => $v ? CarbonImmutable::parse($v, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z') : null;

            return ['id' => (int) $i->id, 'email' => $i->email, 'login' => $i->login, 'name' => $i->name, 'status' => Invitations::status($i), 'by' => $by[$i->invited_by] ?? null, 'created_at' => $iso($i->created_at),
                'expires_at' => $iso($i->expires_at), 'last_sent_at' => $iso($i->last_sent_at), 'sends' => (int) $i->sends, 'used_at' => $iso($i->used_at),
                'cameras' => collect(Invitations::rights($i))->map(fn ($r) => ($cams[$r['camera_id']] ?? '#'.$r['camera_id']).(! empty($r['ptz']) ? ' (PTZ)' : '').(! empty($r['export']) ? ' (export)' : ''))->values()];
        });

        return response()->json(['invitations' => $rows, 'required' => Invitations::required()])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string,mixed> */
    private function rights(Request $request): array
    {
        $d = $request->validate(['rights' => ['present', 'array', 'max:64'], 'rights.*.camera_id' => ['required', 'integer', 'exists:cameras,id', 'distinct'], 'rights.*.ptz' => ['required', 'boolean'], 'rights.*.export' => ['required', 'boolean']]);

        return array_map(fn ($r) => ['camera_id' => (int) $r['camera_id'], 'ptz' => (bool) $r['ptz'], 'export' => (bool) $r['export']], array_values($d['rights']));
    }

    private function send(object $inv, string $token, User $by): ?string
    {
        $url = Invitations::url($token);
        if ($url === null) {
            return 'Le nom de domaine du panneau n\'est pas enregistré : impossible de fabriquer le lien (Accès et annuaire).';
        }
        try {
            app(MailSender::class)->send($inv->email, 'Invitation à NVR', Invitations::body($inv, (string) ($by->name ?: $by->login), $url));
        } catch (MailUnavailable $e) {
            Audit::record('invitation_mail_failed', $by->id, $by->login, mb_substr($e->getMessage(), 0, 200));

            return 'L\'e-mail n\'a pas pu être envoyé : '.mb_substr($e->getMessage(), 0, 200);
        }

        return null;
    }

    public function create(Request $request): JsonResponse
    {
        $d = $request->validate(['email' => ['required', 'string', 'max:254', 'email:filter']]);
        $rights = $this->rights($request);
        $email = mb_strtolower(trim($d['email']));
        $dir = app(Directory::class);
        if (! $dir->enabled()) {
            return response()->json(['message' => 'L\'annuaire LDAP n\'est pas activé : les invitations ne concernent que ses comptes (Accès et annuaire).'], 409);
        }
        if (! app(MailSender::class)->configured()) {
            return response()->json(['message' => 'Le SMTP n\'est pas configuré : impossible d\'envoyer l\'invitation (Accès et annuaire).'], 409);
        }
        try {
            $m = $dir->findByMail($email);
        } catch (DirectoryAmbiguous) {
            return response()->json(['message' => 'Plusieurs comptes de l\'annuaire ont cette adresse : corrigez l\'annuaire (une adresse = un compte).'], 422);
        } catch (DirectoryUnavailable $e) {
            return response()->json(['message' => 'L\'annuaire est injoignable : '.mb_substr($e->getMessage(), 0, 160)], 503);
        }
        if (! $m) {
            return response()->json(['message' => 'Aucun compte de l\'annuaire ne correspond à cette adresse. L\'invitation ne crée jamais de compte : la personne doit déjà exister dans l\'annuaire.'], 422);
        }
        if (! $m->authorized) {
            return response()->json(['message' => 'Ce compte existe mais n\'appartient à aucun groupe NVR (nvr_admins, nvr_users, nvr_viewers) : ajoutez-le à un groupe dans l\'annuaire d\'abord.'], 422);
        }
        if ($m->role === 'admin' && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Seul le super-administrateur peut inviter un compte administrateur.'], 403);
        }
        if (User::where('login', $m->login)->exists()) {
            return response()->json(['message' => 'Cette personne a déjà un compte NVR : réglez ses droits dans « Utilisateurs ».'], 409);
        }
        $pending = DB::table('invitations')->where('login', $m->login)->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->exists();
        if ($pending) {
            return response()->json(['message' => 'Une invitation est déjà en attente pour cette personne : renvoyez-la ou révoquez-la.'], 409);
        }
        [$token, $hash] = Invitations::mint();
        $now = now('UTC');
        $id = DB::table('invitations')->insertGetId(['email' => mb_strtolower($m->email), 'login' => $m->login, 'name' => mb_substr($m->name, 0, 120), 'token_hash' => $hash, 'rights' => json_encode($rights),
            'invited_by' => $request->user()->id, 'created_at' => $now, 'expires_at' => $now->copy()->addHours(Invitations::TTL_HOURS), 'last_sent_at' => $now, 'sends' => 1]);
        $inv = DB::table('invitations')->find($id);
        if ($err = $this->send($inv, $token, $request->user())) {
            DB::table('invitations')->where('id', $id)->delete();                      // rien ne reste si l'e-mail n'est pas parti

            return response()->json(['message' => $err], 502);
        }
        Audit::record('invitation_sent', $request->user()->id, $request->user()->login, "compte {$m->login}, ".count($rights).' caméra(s)');

        return response()->json(['ok' => true, 'id' => $id, 'login' => $m->login, 'name' => $m->name]);
    }

    public function resend(Request $request, int $id): JsonResponse
    {
        $inv = DB::table('invitations')->find($id);
        abort_unless($inv, 404);
        if ($inv->used_at !== null || $inv->revoked_at !== null) {
            return response()->json(['message' => 'Cette invitation n\'est plus en attente.'], 409);
        }
        if ($inv->sends >= Invitations::MAX_SENDS) {
            return response()->json(['message' => 'Nombre maximal d\'envois atteint : créez une nouvelle invitation.'], 429);
        }
        if ($inv->last_sent_at && CarbonImmutable::parse($inv->last_sent_at, 'UTC')->diffInSeconds(now('UTC'), true) < Invitations::RESEND_GAP_S) {
            return response()->json(['message' => 'Un e-mail vient d\'être envoyé : patientez quelques minutes avant de le renvoyer.'], 429);
        }
        $this->guardInvitee($request, $inv);
        [$token, $hash] = Invitations::mint();                                         // nouveau lien : l'ancien cesse de fonctionner
        $now = now('UTC');
        DB::table('invitations')->where('id', $id)->update(['token_hash' => $hash, 'expires_at' => $now->copy()->addHours(Invitations::TTL_HOURS), 'last_sent_at' => $now, 'sends' => $inv->sends + 1]);
        if ($err = $this->send(DB::table('invitations')->find($id), $token, $request->user())) {
            return response()->json(['message' => $err], 502);
        }
        Audit::record('invitation_resent', $request->user()->id, $request->user()->login, "compte {$inv->login}");

        return response()->json(['ok' => true]);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $inv = DB::table('invitations')->find($id);
        abort_unless($inv, 404);
        $this->guardInvitee($request, $inv);
        DB::table('invitations')->where('id', $id)->whereNull('used_at')->update(['revoked_at' => now('UTC')]);
        Audit::record('invitation_revoked', $request->user()->id, $request->user()->login, "compte {$inv->login}");

        return response()->json(['ok' => true]);
    }

    /** Un administrateur de l'annuaire ne gère pas les invitations d'un compte administrateur. */
    private function guardInvitee(Request $request, object $inv): void
    {
        if ($request->user()->isSuperAdmin()) {
            return;
        }
        $u = User::where('login', $inv->login)->first();
        abort_if($u && $u->isAdmin(), 403);
    }

    /** Super-administrateur : exiger une invitation pour tout NOUVEAU compte de l'annuaire (les comptes existants ne sont pas touchés). */
    public function setRequired(Request $request): JsonResponse
    {
        $d = $request->validate(['required' => ['required', 'boolean']]);
        Settings::set('invite_required', $d['required'] ? '1' : '0');
        Audit::record($d['required'] ? 'invite_required_on' : 'invite_required_off', $request->user()->id, $request->user()->login);

        return response()->json(['ok' => true]);
    }
}
