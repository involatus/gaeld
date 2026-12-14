<?php

namespace App\Domains\TachlyIntegration\Http\Controllers;

use App\Domains\TachlyIntegration\Services\TachlyWebhookService;
use App\Http\Controllers\Controller;
use App\Support\Rules\ValidWebhookUrl;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class WebhookController extends Controller
{
    public function __construct(private readonly TachlyWebhookService $webhooks) {}

    /**
     * Create (or re-activate) the club org's webhook to Tachly and return its signing secret.
     * Idempotent per (organization, url). See TachlyWebhookService.
     *
     * @urlParam tachlyClubId string required
     *
     * @bodyParam url string required Public HTTPS endpoint (upstream's ValidWebhookUrl).
     * @bodyParam events string[] required Upstream WebhookEvent values, e.g. ["invoice.payment_recorded"].
     */
    public function ensure(Request $request, string $tachlyClubId): JsonResponse
    {
        // max:255 is the webhooks.url column (varchar(255)). Upstream's StoreWebhookRequest
        // allows 2048, so a longer URL there fails at the INSERT with a 500 instead of a 422.
        $validator = Validator::make($request->all(), [
            'url' => ['required', 'string', 'url', 'max:255', new ValidWebhookUrl],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'code' => 'validation_error'], 422);
        }
        $validated = $validator->validated();

        try {
            $result = $this->webhooks->ensure($tachlyClubId, $validated['url'], $validated['events']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'not_found'], 404);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'validation_error'], 422);
        }

        return response()->json($result, $result['was_already_registered'] ? 200 : 201);
    }
}
