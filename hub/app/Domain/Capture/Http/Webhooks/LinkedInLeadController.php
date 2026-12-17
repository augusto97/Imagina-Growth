<?php

declare(strict_types=1);

namespace App\Domain\Capture\Http\Webhooks;

use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Support\Http\WebhookGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET|POST /webhooks/linkedin/leads`: el webhook de Lead Sync de la app de LinkedIn de la plataforma (0.66.0).
 * https://learn.microsoft.com/linkedin/shared/api-guide/webhook-validation
 *
 * - **Validación** (GET `?challengeCode=`): LinkedIn la repite cada 2 horas; se responde en el momento con
 *   `challengeResponse` = HMAC-SHA256 en hexadecimal del `challengeCode` con el Client Secret. Solo se firma un UUID
 *   (el `challengeCode` de LinkedIn es un UUID de tipo 4, según su documentación): antes se firmaba cualquier texto, y
 *   pedir el reto de `hmacsha256=` + un cuerpo inventado daba la `X-LI-Signature` válida de ese cuerpo (0.67.0,
 *   auditoría C1).
 * - **Aviso** (POST): `X-LI-Signature` = HMAC-SHA256 en hexadecimal de `hmacsha256=` + el cuerpo, con el Client Secret;
 *   se compara en tiempo constante. Cada aviso trae la URN de la respuesta y la cuenta publicitaria (`owner`): la
 *   respuesta se lee por la API en la cola (ProcessAdLead). Los avisos repetidos no crean otra fila (ReceiveAdLead).
 *   `DELETED` no borra nada aquí [verificar qué espera LinkedIn].
 *
 * La firma se revisa **antes** del tope de toda la instalación (`igr-hooks.per_minute.linkedin`): la basura con firma
 * mala cuenta por red (`WebhookGuard`) y ya no deja a los avisos reales sin cupo (0.67.0, auditoría C2).
 *
 * Responde 200 en cuanto lo deja en la cola. Sin sesión ni CSRF (routes/public).
 */
final class LinkedInLeadController
{
    /** El `challengeCode` que firma la validación: un UUID (8-4-4-4-12 en hexadecimal), nada más. */
    public const CHALLENGE = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public function challenge(Request $request): JsonResponse
    {
        $code = $request->query('challengeCode');
        $secret = (string) config('igr-connections.linkedin.client_secret');
        if (! is_string($code) || preg_match(self::CHALLENGE, $code) !== 1 || $secret === '') {
            return response()->json(['error' => 'invalid_challenge'], 400);
        }

        return response()->json(['challengeCode' => $code, 'challengeResponse' => hash_hmac('sha256', $code, $secret)]);
    }

    public function __invoke(Request $request, LinkedInLeads $leads): Response
    {
        $raw = $request->getContent();
        if (strlen($raw) > (int) config('igr-capture.google_max_body_kb', 64) * 1024) {
            return response()->json(['error' => 'too_large'], 413);
        }
        $secret = (string) config('igr-connections.linkedin.client_secret');
        $signature = strtolower(trim((string) $request->header('X-LI-Signature', '')));
        if ($secret === '' || $signature === '' || ! hash_equals(hash_hmac('sha256', 'hmacsha256='.$raw, $secret), $signature)) {
            return WebhookGuard::reject($request, 'linkedin', response()->json(['error' => 'invalid_signature'], 403));
        }
        if (($limited = WebhookGuard::overAccount($request, 'linkedin', 'all')) !== null) {
            return $limited;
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
