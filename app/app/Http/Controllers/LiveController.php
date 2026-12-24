<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Support\Audit;
use App\Support\CameraAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Direct : liste des caméras visibles et dispositions enregistrées PAR UTILISATEUR. Droits relus côté serveur à chaque appel. */
class LiveController extends Controller
{
    public const SIZES = [1, 4, 6, 9, 16];

    public function index(Request $request)
    {
        $ids = CameraAccess::visibleIds($request->user());
        $cams = Camera::whereIn('id', $ids)->orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values();

        return view('home', ['cameras' => $cams, 'layouts' => $this->layoutsFor($request)]);
    }

    public function layouts(Request $request): JsonResponse
    {
        return response()->json($this->layoutsFor($request));
    }

    public function save(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:40'],
            'size' => ['required', 'integer', Rule::in(self::SIZES)],
            'cells' => ['present', 'array', 'max:64'],
            'cells.*' => ['integer'],
        ]);
        $visible = CameraAccess::visibleIds($request->user());
        // Jamais de caméra sans droit dans une disposition, même si le client en envoie.
        $cells = array_values(array_unique(array_values(array_filter(array_map('intval', $d['cells']), fn ($i) => in_array($i, $visible, true)))));
        $count = DB::table('layouts')->where('user_id', $request->user()->id)->where('name', '!=', trim($d['name']))->count();
        abort_if($count >= 20, 422, 'Trop de dispositions enregistrées (20 maximum).');
        DB::table('layouts')->upsert(
            [['user_id' => $request->user()->id, 'name' => trim($d['name']), 'size' => $d['size'], 'cells' => json_encode($cells), 'created_at' => now(), 'updated_at' => now()]],
            ['user_id', 'name'], ['size', 'cells', 'updated_at']
        );

        return response()->json($this->layoutsFor($request));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        // Filtré par utilisateur : on ne supprime jamais la disposition d'un autre.
        DB::table('layouts')->where('id', $id)->where('user_id', $request->user()->id)->delete();

        return response()->json($this->layoutsFor($request));
    }

    private function layoutsFor(Request $request): array
    {
        $visible = CameraAccess::visibleIds($request->user());

        return DB::table('layouts')->where('user_id', $request->user()->id)->orderBy('name')->get()->map(fn ($l) => [
            'id' => $l->id, 'name' => $l->name, 'size' => (int) $l->size,
            'cells' => array_values(array_filter(json_decode($l->cells, true) ?: [], fn ($i) => in_array($i, $visible, true))),
        ])->all();
    }
}
