<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SepayWebhookRequest;
use App\Services\SepayWebhookService;
use Illuminate\Http\JsonResponse;

class SepayWebhookController extends Controller
{
    public function __invoke(
        SepayWebhookRequest $request,
        SepayWebhookService $webhookService
    ): JsonResponse {
        $webhookService->process($request->validated());

        return response()->json(['success' => true]);
    }
}
