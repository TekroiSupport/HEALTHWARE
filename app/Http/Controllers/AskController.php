<?php

namespace App\Http\Controllers;

use App\Domain\Ask\AskIntents;
use App\Services\AskTekai;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ask TEKAI (docs/SPEC.md section 17): the question box in the top bar, and its own page on a phone.
 */
class AskController extends Controller
{
    public function page(): Response
    {
        return Inertia::render('Ask/Index', ['examples' => AskIntents::help()['examples']]);
    }

    public function answer(Request $request, AskTekai $ask): JsonResponse
    {
        $q = $request->validate(['q' => ['required', 'string', 'max:300']])['q'];

        return response()->json($ask->answer($request->user(), $q))->header('Cache-Control', 'no-store');
    }
}
