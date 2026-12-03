<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Messaging\MessageRules;
use App\Http\Controllers\Controller;
use App\Services\Messenger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Delivery statuses from WhatsApp Business [decision D14] (docs/SPEC.md section 17). The
 * provider first checks the address (GET, with the verify token), then posts signed callbacks.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $token = (string) config('services.whatsapp.verify_token');
        if ($token === '' || $request->query('hub_mode') !== 'subscribe' || ! hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response('Forbidden', 403);
        }

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, Messenger $messenger): Response
    {
        if (! MessageRules::validSignature($request->getContent(), $request->header('X-Hub-Signature-256'), config('services.whatsapp.app_secret'))) {
            return response('Forbidden', 403);
        }
        foreach (MessageRules::statusUpdates((array) $request->json()->all()) as $u) {
            $messenger->delivery($u['ref'], $u['status'], $u['at'], $u['error']);
        }

        return response('', 200);
    }
}
