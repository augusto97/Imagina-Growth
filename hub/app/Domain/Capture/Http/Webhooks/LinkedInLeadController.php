<?php

declare(strict_types=1);

namespace App\Domain\Capture\Http\Webhooks;

use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\LinkedIn\LinkedInApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `GET|POST /webhooks/linkedin/leads`: el webhook de Lead Sync de la app de LinkedIn de la plataforma (0.66.0).
 * https://learn.microsoft.com/linkedin/shared/api-guide/webhook-validation
 *
 * - **Validación** (GET `?challengeCode=`): LinkedIn la repite cada 2 horas; se responde en el momento con
 *   `challengeResponse` = HMAC-SHA256 en hexadecimal del `challengeCode` con el Client Secret.
 * - **Aviso** (POST): `X-LI-Signature` = HMAC-SHA256 en hexadecimal de `hmacsha256=` + el cuerpo, con el Client Secret;
 *   se compara en tiempo constante. Cada aviso trae la URN de la respuesta y la cuenta publicitaria (`owner`): la
 *   respuesta se lee por la API en la cola (ProcessAdLead). Los avisos repetidos no crean otra fila (ReceiveAdLead).
 *   `DELETED` no borra nada aquí [verificar qué espera LinkedIn].
 *
 * Responde 200 en cuanto lo deja en la cola. Sin sesión ni CSRF (routes/public).
 */
final class LinkedInLeadController
{
    public function challenge(Request $request): JsonResponse
    {
        $code = $request->query('challengeCode');
        $secret = (string) config('igr-connections.linkedin.client_secret');
        if (! is_string($code) || $code === '' || strlen($code) > 200 || $secret === '') {
            return response()->json(['error' => 'invalid_challenge'], 400);
        }

        return response()->json(['challengeCode' => $code, 'challengeResponse' => hash_hmac('sha256', $code, $secret)]);
    }

    public function __invoke(Request $request, LinkedInLeads $leads): JsonResponse
    {
        $raw = $request->getContent();
        if (strlen($raw) > (int) config('igr-capture.google_max_body_kb', 64) * 1024) {
            return response()->json(['error' => 'too_large'], 413);
        }
        if (RateLimiter::tooManyAttempts('igr-capture:linkedin', 1200)) {
            return response()->json(['error' => 'too_many_requests'], 429);
        }
        RateLimiter::hit('igr-capture:linkedin', 60);
        $secret = (string) config('igr-connections.linkedin.client_secret');
        $signature = strtolower(trim((string) $request->header('X-LI-Signature', '')));
        if ($secret === '' || $signature === '' || ! hash_equals(hash_hmac('sha256', 'hmacsha256='.$raw, $secret), $signature)) {
            Log::warning('igr.capture.linkedin_bad_signature');

            return response()->json(['error' => 'invalid_signature'], 403);
        }
        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'invalid_payload'], 422);
        }
        $notices = array_is_list($payload) ? $payload : [$payload];
        $queued = 0;
        foreach ($notices as $notice) {
            if (! is_array($notice) || ($notice['leadAction'] ?? 'CREATED') !== 'CREATED') {
                continue;
            }
            $urn = is_string($notice['leadGenFormResponse'] ?? null) ? $notice['leadGenFormResponse'] : '';
            $responseId = preg_match('/^urn:li:leadGenFormResponse:([A-Za-z0-9_-]{1,100})$/', $urn, $m) === 1 ? $m[1] : null;
            $account = LinkedInApi::idOf($notice['owner']['sponsoredAccount'] ?? null);
            if ($responseId === null || $account === null) {
                continue;
            }
            $sources = LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::LINKEDIN)->where('external_id', $account)->where('status', 'active')->get();
            foreach ($sources as $source) {
                $queued += $leads->receive($source, ['id' => $responseId, 'leadGenForm' => $notice['leadGenForm'] ?? null], false) ? 1 : 0;
            }
        }

        return response()->json(['ok' => true, 'queued' => $queued]);
    }
}
