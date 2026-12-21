<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Notifications\EmailWebhookIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** W4: Resend email delivery events (delivered, bounced, complained, …). */
class EmailWebhookController extends Controller
{
    public function resend(Request $request, EmailWebhookIngestor $ingestor): JsonResponse
    {
        [$status, $outcome] = $ingestor->ingest($request);

        return response()->json(['status' => $outcome], $status);
    }
}
