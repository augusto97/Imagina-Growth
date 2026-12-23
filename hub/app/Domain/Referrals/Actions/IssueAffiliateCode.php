<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Actions;

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Support\ReferralCodes;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteLine;
use App\Support\Net\ClientIp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Código de un solo uso por clic para afiliados (0.56.0, modulos.md M14, api-connector.md §8.3): la visita que llega
 * con `?ref=` de un afiliado activo con `unique_codes` encendido recibe su propio cupón de un solo uso en la tienda
 * (`CouponIssuer`, `source_type: affiliate`, `source_id` = el afiliado). El mismo navegador (`anonymous_id`, guardado
 * solo como hash) con el mismo afiliado recibe el mismo código mientras siga activo, vigente y sin usar; eso no cuenta
 * en los topes. Un código nuevo cuenta en los topes de `UniqueCodes` (por IP con hash, por afiliado y por sitio).
 * Si la tienda no lo crea en 3 segundos lo termina la cola, y lo recibe la siguiente página de esa visita (0.84.0).
 * Debe correr dentro del contexto del espacio de trabajo.
 *
 * Lanza RuntimeException con `getMessage()` = `not_available`, `rate_limited` o `coupon_failed`.
 */
final class IssueAffiliateCode
{
    public const NOT_AVAILABLE = 'not_available';

    public const RATE_LIMITED = 'rate_limited';

    public const COUPON_FAILED = 'coupon_failed';

    /** Después, esa visita ya se fue. */
    private const GIVE_UP_HOURS = 2;

    public function __construct(private readonly ReferralCodes $codes, private readonly CouponIssuer $coupons) {}

    /**
     * @return array{coupon: CouponIssued, affiliate: Affiliate, reused: bool}
     *
     * @throws RuntimeException
     */
    public function handle(Site $site, string $ref, string $anonymousId, ?string $ip): array
    {
        $affiliate = $this->codes->affiliateFor($ref);
        if ($affiliate === null || ! UniqueCodes::enabled($affiliate)) {
            $this->hitIp($ip);

            throw new RuntimeException(self::NOT_AVAILABLE);
        }
        $visitor = UniqueCodes::visitorHash($anonymousId);
        $existing = $this->existing($site, $affiliate, $visitor);
        if ($existing !== null) {
            return self::reuse($existing, $affiliate);
        }

        // Un código por navegador y afiliado aunque lleguen dos peticiones a la vez.
        $lock = Cache::lock('igr:aff-code:'.$affiliate->id.':'.$visitor, 20);
        try {
            $lock->block(8);
        } catch (LockTimeoutException) {
            throw new RuntimeException(self::RATE_LIMITED);
        }
        try {
            $existing = $this->existing($site, $affiliate, $visitor);
            if ($existing !== null) {
                return self::reuse($existing, $affiliate);
            }
            $this->guard($site, $affiliate, $ip);
            $settings = UniqueCodes::of($affiliate);
            try {
                $coupon = $this->coupons->issue(new CouponSpec(
                    kind: $settings['kind'],
                    amount: $settings['amount'],
                    sourceType: UniqueCodes::SOURCE_TYPE,
                    sourceId: $affiliate->id,
                    contactId: null,
                    expiresInDays: $settings['expires_in_days'],
                    prefix: $affiliate->link_code,
                    restrictToContact: false,
                    siteId: $site->id,
                    description: mb_substr(__('Código único de :name (afiliado)', ['name' => $affiliate->name]), 0, 200),
                    maxSeconds: SiteLine::VISIT_SECONDS,
                ));
            } catch (CouponIssueException $e) {
                if ($e->coupon !== null) {
                    // La cola lo termina y la siguiente página de esta visita lo recibe, sin pedirle otro a la tienda.
                    $e->coupon->forceFill(['visitor_hash' => $visitor])->save();
                    FinishCoupon::later($e->coupon, hours: self::GIVE_UP_HOURS);
                }

                throw new RuntimeException(self::COUPON_FAILED, 0, $e);
            }
            $coupon->forceFill(['visitor_hash' => $visitor])->save();

            return ['coupon' => $coupon, 'affiliate' => $affiliate, 'reused' => false];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{coupon: CouponIssued, affiliate: Affiliate, reused: bool}
     */
    private static function reuse(CouponIssued $coupon, Affiliate $affiliate): array
    {
        // La tienda todavía lo está creando: la próxima página lo recibe.
        return $coupon->status === 'active' ? ['coupon' => $coupon, 'affiliate' => $affiliate, 'reused' => true] : throw new RuntimeException(self::COUPON_FAILED);
    }

    /** El código que ya tiene ese navegador con ese afiliado en ese sitio, si sigue sirviendo o está en camino. */
    private function existing(Site $site, Affiliate $affiliate, string $visitor): ?CouponIssued
    {
        return CouponIssued::query()->where('source_type', UniqueCodes::SOURCE_TYPE)->where('source_id', $affiliate->id)->where('site_id', $site->id)
            ->where('visitor_hash', $visitor)->whereIn('status', ['active', 'pending'])->whereNull('redeemed_order_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('created_at')->first();
    }

    /** Los topes de códigos nuevos: cuenta el intento en cada uno solo si ninguno está lleno. */
    private function guard(Site $site, Affiliate $affiliate, ?string $ip): void
    {
        $limits = [
            self::ipKey($ip) => [UniqueCodes::PER_IP_PER_HOUR, 3600],
            'igr-aff-code:affiliate:'.$affiliate->id => [UniqueCodes::PER_AFFILIATE_PER_DAY, 86400],
            'igr-aff-code:site:'.$site->id => [UniqueCodes::PER_SITE_PER_MINUTE, 60],
        ];
        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new RuntimeException(self::RATE_LIMITED);
            }
        }
        foreach ($limits as $key => [, $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }

    /** Un `ref` que no da códigos también cuenta en el tope por IP (nadie prueba códigos sin freno). */
    private function hitIp(?string $ip): void
    {
        $key = self::ipKey($ip);
        if (! RateLimiter::tooManyAttempts($key, UniqueCodes::PER_IP_PER_HOUR)) {
            RateLimiter::hit($key, 3600);
        }
    }

    private static function ipKey(?string $ip): string
    {
        return 'igr-aff-code:ip:'.ClientIp::key($ip);
    }
}
