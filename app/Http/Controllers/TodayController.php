<?php

namespace App\Http\Controllers;

use App\Domain\Field\SyncRules;
use App\Services\FieldPack;
use App\Services\FieldSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The field app's Today and Sync screens (docs/SPEC.md section 14, prototype "Today" and "Sync"):
 * what the phone keeps for working without signal, and where it sends what was done offline.
 */
class TodayController extends Controller
{
    public function __construct(private readonly FieldPack $pack, private readonly FieldSync $sync) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Field/Today', ['pack' => $this->pack->build($request->user())]);
    }

    public function pack(Request $request): JsonResponse
    {
        return response()->json($this->pack->build($request->user()))->header('Cache-Control', 'no-store');
    }

    public function syncScreen(): Response
    {
        return Inertia::render('Field/Sync');
    }

    /**
     * One change made on the phone. Always answers 200 with applied, conflict or failed, so the
     * phone can tell "the server said no" from "no signal".
     */
    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'uuid'],
            'kind' => ['required', 'in:'.implode(',', SyncRules::KINDS)],
            'payload' => ['required', 'array'],
            'keep_mine' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->sync->apply($request->user(), $data['client_id'], $data['kind'], $data['payload'], (bool) ($data['keep_mine'] ?? false)));
    }
}
