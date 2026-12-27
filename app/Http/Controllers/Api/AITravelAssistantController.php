<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Properties\AISearchRequest;
use App\Services\AITravelAssistantService;

class AITravelAssistantController extends Controller
{
    public function __invoke(
        AISearchRequest $request,
        AITravelAssistantService $assistant
    ) {
        try {
            return response()->json($assistant->reply($request->validated('query')));
        } catch (\Throwable $e) {
            report($e); // log the real error

            return response()->json(['message' => __('messages.ai_search_unavailable')], 503);
        }
    }
}
