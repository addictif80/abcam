<?php

namespace App\Http\Controllers;

use App\Support\CameraAccess;
use App\Support\UsageTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Battement du direct : la page annonce, une fois par minute, les caméras réellement affichées (droit « voir » revérifié pour chacune). */
class UsageController extends Controller
{
    public function ping(Request $request): JsonResponse
    {
        $d = $request->validate(['cameras' => ['required', 'array', 'min:1', 'max:16'], 'cameras.*' => ['integer', 'min:1']]);
        foreach (array_unique($d['cameras']) as $id) {
            if (CameraAccess::can($request->user(), (int) $id, 'view')) {
                UsageTracker::hit((int) $request->user()->id, (int) $id, 'live');
            }
        }

        return response()->json(['ok' => true]);
    }
}
