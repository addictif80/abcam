<?php

namespace App\Support;

use App\Models\Camera;

/** Pousse la liste des caméras (identifiants déchiffrés, uniquement vers le socket local de nvr-core) pour créer les flux go2rtc. */
final class CameraSync
{
    /** @return array{ok:bool,detail:?string} */
    public static function push(?CoreClient $core = null): array
    {
        $core ??= app(CoreClient::class);
        $cams = [];
        foreach (Camera::query()->orderBy('id')->get() as $c) {
            $cred = $c->credentialsPlain();
            if (! $cred) {
                continue;
            }
            $eff = HouseMode::effective($c);
            $cams[] = [
                'id' => $c->id, 'ip' => $c->ip, 'rtsp_port' => $c->rtsp_port, 'onvif_port' => $c->onvif_port,
                'stream_main_path' => $c->stream_main_path, 'stream_sub_path' => $c->stream_sub_path,
                'username' => $cred['u'], 'password' => $cred['p'], 'enabled' => (bool) $c->enabled,
                'ptz_plan' => PtzPlan::for($c->id, $eff['patrol']),
                'record' => ['mode' => $eff['record_mode'], 'audio' => (bool) $c->record_audio, 'pre_s' => (int) $c->pre_roll_s, 'post_s' => (int) $c->post_roll_s, 'schedule' => $c->record_schedule ? $c->record_schedule + ['tz' => (string) config('nvr.timezone')] : null, 'detect' => $eff['detect']],
                'ai' => Ai::cameraForCore($c->ai),
                'light' => ['enabled' => (bool) (($c->light ?? [])['enabled'] ?? false)],
                'faces' => ['enabled' => Faces::cameraActive($c)],
            ];
        }
        try {
            [$code, $res] = $core->post('/sync', ['cameras' => $cams, 'ai' => Ai::forCore(), 'offsite' => Offsite::forCore(), 'faces' => Faces::forCore()]);
        } catch (CoreUnavailable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }

        return ['ok' => $code === 200, 'detail' => $code === 200 ? null : (string) ($res['error'] ?? 'erreur '.$code)];
    }
}
