<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Http\Public;

use App\Domain\Identity\SiteToken;
use App\Domain\Referrals\Support\Fingerprints;
use App\Domain\Referrals\Support\ReferralEvents;
use App\Domain\Referrals\Support\ThanksInvite;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Http\SiteResolver;
use App\Support\Net\ClientIp;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Invitar a referir en la página de gracias del pedido (0.34.0, revisión de módulos W7, api-connector.md §8.3). Sin
 * sesión: lo protege el token del pedido que imprimió el plugin (`igrOrder.token`, 24 horas).
 *
 * - `GET /p/{clave}/referral/order?t=<token>` → `200 {code, link, share_text, friend_reward, referrer_reward}` del
 *   comprador; `202 {pending: true}` si el pedido aún no llega al hub (el navegador vuelve a preguntar); `401` con un
 *   token inválido o vencido; `404` sin programa, con la invitación apagada o con un sitio desconocido.
 * - `POST /p/{clave}/referral/order` `{"t", "channel"}` → `202` y `referral.shared` (como `me/share`).
 *
 * Respuestas `no-store` (son de una persona) y un límite por IP con hash (`429`).
 */
final class ReferralOrderController
{
    private const CHANNELS = ['whatsapp', 'copy', 'email', 'other'];

    public function __construct(private readonly SiteResolver $sites, private readonly CurrentWorkspace $current) {}

    public function show(Request $request, string $publicKey, ThanksInvite $invite): JsonResponse
    {
        return $this->handle($request, $publicKey, is_string($request->query('t')) ? $request->query('t') : null, function (Site $site, string $order, array $cors) use ($invite): JsonResponse {
            $data = $invite->forOrder($site, $order);
            if ($data === null) {
                return self::json(['error' => 'program_inactive'], 404, $cors);
            }

            return $data === ThanksInvite::PENDING ? self::json(['pending' => true], 202, $cors) : self::json($data, 200, $cors);
        });
    }

    public function share(Request $request, string $publicKey, ThanksInvite $invite, ReferralEvents $events, Fingerprints $fingerprints): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $channel = is_string($body['channel'] ?? null) && in_array($body['channel'], self::CHANNELS, true) ? $body['channel'] : 'other';

        return $this->handle($request, $publicKey, is_string($body['t'] ?? null) ? $body['t'] : null, function (Site $site, string $order, array $cors) use ($request, $invite, $events, $fingerprints, $channel): JsonResponse {
            $data = $invite->forOrder($site, $order);
            if ($data === null) {
                return self::json(['error' => 'program_inactive'], 404, $cors);
            }
            if ($data === ThanksInvite::PENDING) {
                return self::json(['pending' => true], 202, $cors);
            }
            $contact = $invite->orderContact($site, $order);
            if ($contact !== null) {
                $fingerprints->record($site->workspace_id, $contact->id, 'ip', $request->ip());
                $events->shared($contact->id, $data['code'], $channel, $site);
            }

            return self::json(['ok' => true], 202, $cors);
        });
    }

    /** @param \Closure(Site, string, array<string, string>): JsonResponse $then */
    private function handle(Request $request, string $publicKey, ?string $token, \Closure $then): JsonResponse
    {
        $resolved = $this->sites->byPublicKey($publicKey);
        $site = $resolved !== null && $resolved[0]->isActive() ? $resolved[0] : null;
        $workspace = $site !== null ? Workspace::query()->find($site->workspace_id) : null;
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $cors = self::cors($request, $site);
        $limiter = 'igr-referral-order:'.ClientIp::key($request);
        if (RateLimiter::tooManyAttempts($limiter, 60)) {
            return self::json(['error' => 'rate_limited'], 429, $cors);
        }
        RateLimiter::hit($limiter, 60);
        $payload = SiteToken::verify($site, $token);
        $order = is_array($payload) && is_string($payload['order'] ?? null) && $payload['order'] !== '' ? $payload['order'] : null;
        if ($order === null) {
            return self::json(['error' => 'invalid_token'], 401, $cors);
        }

        return $this->current->run($workspace, fn (): JsonResponse => $then($site, $order, $cors));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $cors
     */
    private static function json(array $data, int $status, array $cors): JsonResponse
    {
        return response()->json($data, $status)->withHeaders($cors + ['Cache-Control' => 'no-store, private']);
    }

    /** @return array<string, string> */
    private static function cors(Request $request, Site $site): array
    {
        $origin = (string) $request->header('Origin');
        $host = parse_url($origin, PHP_URL_HOST);
        $allowed = is_string($host) && in_array(strtolower($host), array_map('strtolower', $site->domains ?? []), true);

        return ($allowed ? ['Access-Control-Allow-Origin' => $origin] : []) + [
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Vary' => 'Origin',
        ];
    }
}
