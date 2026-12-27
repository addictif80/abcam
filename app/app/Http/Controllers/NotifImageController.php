<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Auth\UserGuard;
use App\Support\CameraAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Image d'une notification : le navigateur la charge SANS session, l'URL signée (5 minutes, liée à une personne) fait foi.
 * On revérifie à chaque appel que cette personne a toujours accès à la caméra. Rien n'est mis en cache.
 */
class NotifImageController extends Controller
{
    public function show(Request $request, int $event)
    {
        $u = User::find((int) $request->query('u'));
        $e = DB::table('events')->where('id', $event)->first(['camera_id', 'image_path', 'bbox_image_path']);
        abort_unless($u && $e && $e->image_path, 404);
        abort_unless(! $u->isDisabled() && UserGuard::valid($u) && CameraAccess::can($u, $e->camera_id, 'view'), 403);
        // La notification montre l'image AVEC le cadre rouge autour du mouvement quand il existe (copie ; l'original reste intact).
        $path = $e->bbox_image_path ?: $e->image_path;
        abort_unless(preg_match('#^ev/(cam\d{1,6}/\d{8}T\d{6}Z_\d{1,9}(?:_b)?\.jpg)$#', $path, $m) === 1, 404);

        return response('', 200, ['X-Accel-Redirect' => '/_e/'.$m[1], 'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
