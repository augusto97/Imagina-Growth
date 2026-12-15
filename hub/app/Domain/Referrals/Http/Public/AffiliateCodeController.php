<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Http\Public;

use App\Domain\Loyalty\Http\Public\PublicSite;
use App\Domain\Recommendations\Support\VisitorResolver;
use App\Domain\Referrals\Actions\IssueAffiliateCode;
use App\Domain\Referrals\Support\ReferralCodes;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * `POST /p/{public_key}/affiliate/code` `{"ref": "ANA10", "aid": "<anonymous_id>"}` (0.56.0, api-connector.md §8.3):
 * el código de un solo uso de la visita que llegó con el enlace de un afiliado (`IssueAffiliateCode`).
 *
 * - `200 {"code", "label", "name", "expires_at"}`: `name` es solo el nombre de pila del afiliado y `expires_at` la
 *   fecha (zona de la tienda) en que vence el cupón.
 * - `404 {"ok": false, "error": {"code": "not_available"}}`: el código no es de un afiliado activo con códigos únicos.
 * - `422 invalid_request` sin `ref` o `aid` válidos; `429 rate_limited` (topes de `UniqueCodes`); `502 coupon_failed`
 *   si la tienda no pudo crear el cupón. Siempre `private, no-store` y CORS solo para los dominios del sitio.
 */
final class AffiliateCodeController
{
    public function __construct(private readonly PublicSite $sites, private readonly CurrentWorkspace $current) {}

    public function __invoke(Request $request, string $publicKey, IssueAffiliateCode $issue): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => ['code' => 'unknown_site']], 404, ['Cache-Control' => 'private, no-store']);
        }
        $body = PublicSite::body($request);
        $ref = is_string($body['ref'] ?? null) && preg_match(ReferralCodes::PATTERN, $body['ref']) === 1 ? $body['ref'] : null;
        $aid = VisitorResolver::cleanAnonymousId($body['aid'] ?? null);
        if ($ref === null || $aid === null) {
            return $this->sites->error($request, $site, 422, 'invalid_request');
        }

        return $this->current->run($workspace, function () use ($request, $site, $workspace, $ref, $aid, $issue): JsonResponse {
            try {
                $result = $issue->handle($site, $ref, $aid, $request->ip());
            } catch (RuntimeException $e) {
                return match ($e->getMessage()) {
                    IssueAffiliateCode::RATE_LIMITED => $this->sites->error($request, $site, 429, 'rate_limited'),
                    IssueAffiliateCode::COUPON_FAILED => $this->sites->error($request, $site, 502, 'coupon_failed'),
                    default => $this->sites->error($request, $site, 404, 'not_available'),
                };
            }
            $coupon = $result['coupon'];

            return response()->json([
                'code' => $coupon->code,
                'label' => UniqueCodes::label($coupon->kind, (string) $coupon->amount, (string) ($site->getAttribute('currency') ?: $workspace->currency), $workspace->locale ?: 'es-CO'),
                'name' => UniqueCodes::firstName($result['affiliate']),
                'expires_at' => $coupon->expires_at?->setTimezone($site->timezone ?: ($workspace->timezone ?: 'America/Bogota'))->toDateString(),
            ])->withHeaders($this->sites->cors($request, $site) + ['Cache-Control' => 'private, no-store']);
        });
    }
}
