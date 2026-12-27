<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Actions;

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Support\CouponStore;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Alerts\CouponTrouble;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Sites\Support\SiteLine;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cupón único en el sitio por el comando `coupon.create` (api-connector.md §6).
 * El código es aleatorio (sin 0/O ni 1/I) y no secuencial; se reintenta con el
 * mismo código, que el plugin trata de forma idempotente.
 *
 * La tienda se llama por su línea (`SiteLine`, 0.84.0): `maxSeconds` como máximo, de a dos órdenes y con descanso si viene
 * fallando. Lo que no alcance se termina en la cola (`FinishCoupon`), y si falla varias veces seguidas el dueño lo sabe
 * (`CouponTrouble`).
 */
final class SiteCouponIssuer implements CouponIssuer
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** Un intento nuevo del mismo origen y persona dentro de estos minutos usa el código del que falló. */
    private const RETRY_MINUTES = 90;

    /** En la cola: segundos que se espera un turno con la tienda. */
    private const QUEUE_WAIT = 5;

    /** Pasadas estas horas sin poder crearlo, los días para usarlo se cuentan de nuevo. */
    private const RENEW_HOURS = 12;

    public function __construct(private readonly SendSiteCommand $command) {}

    public function issue(CouponSpec $spec): CouponIssued
    {
        $site = $spec->siteId !== null
            ? Site::query()->find($spec->siteId)
            : Site::query()->mainSite()->first();
        if ($site === null) {
            throw new CouponIssueException(__('No hay un sitio conectado para crear el cupón.'));
        }
        // Una web donde no se crean cupones (0.95.0): los crea la tienda del negocio. Sin ninguna no queda uno a medias que nadie va a terminar.
        $site = CouponStore::for($site);
        if ($site === null) {
            throw new CouponIssueException(__('En tu web no podemos crear cupones.'));
        }
        $coupon = $this->unfinished($site, $spec) ?? CouponIssued::query()->create([
            'workspace_id' => $site->workspace_id,
            'site_id' => $site->id,
            'code' => self::code($spec->prefix),
            'contact_id' => $spec->contactId,
            'source_type' => $spec->sourceType,
            'source_id' => $spec->sourceId,
            'kind' => $spec->kind,
            'amount' => $spec->amount,
            'rules' => array_filter([
                'minimum_amount' => $spec->minimumAmount,
                'product_ids' => $spec->productIds,
                'category_ids' => $spec->categoryIds,
                'individual_use' => $spec->individualUse,
                'first_purchase_only' => $spec->firstPurchaseOnly ?: null,
                // Para volver a pedirlo con los mismos datos: con otros, el plugin lo toma por un cupón distinto.
                'description' => mb_substr($spec->description ?? __('Cupón de Imagina Growth'), 0, 200),
                'any_email' => $spec->restrictToContact ? null : true,
            ], fn ($v) => $v !== null && $v !== []),
            'expires_at' => self::expiry($site, $spec->expiresInDays),
            'status' => 'pending',
        ]);
        if ($spec->maxSeconds <= 0) {
            throw new CouponIssueException(__('El cupón se crea en un momento.'), coupon: $coupon);
        }

        return $this->request($coupon, $site, $spec->maxSeconds, $spec->maxSeconds > SiteLine::VISIT_SECONDS ? self::QUEUE_WAIT : 0, 'failed');
    }

    /**
     * Otro intento, desde la cola, con un cupón que quedó pendiente. Si vuelve a fallar sigue pendiente y lanza lo mismo que
     * `issue()`. Con una demora larga, los días para usarlo se cuentan desde que se crea.
     */
    public function finish(CouponIssued $coupon): CouponIssued
    {
        $site = Site::query()->find($coupon->site_id);
        if ($site === null || ! $site->isActive()) {
            throw new CouponIssueException(__('No hay un sitio conectado para crear el cupón.'), coupon: $coupon);
        }
        $created = $coupon->getAttribute('created_at');
        $renewed = $created !== null && $coupon->expires_at !== null && $created->diffInHours(now()) >= self::RENEW_HOURS
            ? self::expiry($site, (int) floor($created->diffInDays($coupon->expires_at))) : null;

        return $this->request($coupon, $site, 10, self::QUEUE_WAIT, 'pending', $renewed);
    }

    /** @param  'failed'|'pending'  $otherwise  cómo queda si la tienda no lo crea */
    private function request(CouponIssued $coupon, Site $site, int $seconds, int $wait, string $otherwise, ?CarbonInterface $expires = null): CouponIssued
    {
        $rules = $coupon->rules ?? [];
        $email = $coupon->contact_id !== null && ! ($rules['any_email'] ?? false) ? Contact::query()->find($coupon->contact_id)?->email : null;
        $args = array_filter([
            'code' => $coupon->code,
            'kind' => $coupon->kind,
            'amount' => (string) $coupon->amount,
            'expires_at' => ($expires ?? $coupon->expires_at)?->copy()->setTimezone($site->timezone ?: 'America/Bogota')->toDateString(),
            'usage_limit' => 1,
            'email_restrictions' => $email !== null ? [$email] : null,
            'individual_use' => $rules['individual_use'] ?? true,
            'minimum_amount' => $rules['minimum_amount'] ?? null,
            'product_ids' => $rules['product_ids'] ?? [],
            'category_ids' => $rules['category_ids'] ?? [],
            'free_shipping' => $coupon->kind === 'free_shipping',
            'first_purchase_only' => $rules['first_purchase_only'] ?? null,
            'description' => $rules['description'] ?? mb_substr(__('Cupón de Imagina Growth'), 0, 200),
        ], fn ($v) => $v !== null && $v !== []);

        try {
            $data = SiteLine::call($site, $seconds, fn () => $this->command->handle($site, 'coupon.create', $args, timeout: $seconds), $wait);
        } catch (RuntimeException $e) {
            // Ya estaba en la tienda: un intento anterior sí lo creó, aunque la respuesta no llegó a tiempo.
            if ($coupon->last_error !== null && $e instanceof SiteCommandRejected && $e->errorCode === 'coupon_exists') {
                CouponTrouble::clear($site);
                $coupon->forceFill(['status' => 'active', 'last_error' => null])->save();

                return $coupon;
            }
            CouponTrouble::note($site, $e);
            $coupon->forceFill(['status' => $otherwise, 'last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            Log::warning('igr.coupon.issue_failed', ['coupon' => $coupon->id, 'site' => $site->id, 'error' => class_basename($e)]);

            throw new CouponIssueException(__('El sitio no pudo crear el cupón: :msg', ['msg' => $e->getMessage()]), 0, $e, $coupon);
        }
        CouponTrouble::clear($site);
        $coupon->forceFill(array_filter(['expires_at' => $expires], fn ($v) => $v !== null)
            + ['status' => 'active', 'external_coupon_id' => isset($data['coupon_id']) ? (string) $data['coupon_id'] : null, 'last_error' => null])->save();

        return $coupon;
    }

    /** El que se le acaba de pedir a la tienda para lo mismo y falló: puede que ella sí lo haya creado. */
    private function unfinished(Site $site, CouponSpec $spec): ?CouponIssued
    {
        if ($spec->sourceId === null || $spec->contactId === null) {
            return null;
        }
        $coupon = CouponIssued::query()->where('source_type', $spec->sourceType)->where('source_id', $spec->sourceId)->where('contact_id', $spec->contactId)
            ->where('site_id', $site->id)->where('status', 'failed')->where('kind', $spec->kind)->where('amount', $spec->amount)
            ->where('created_at', '>=', now()->subMinutes(self::RETRY_MINUTES))->orderByDesc('id')->first();

        return $coupon !== null && ($coupon->rules['minimum_amount'] ?? null) === $spec->minimumAmount && ($coupon->rules['product_ids'] ?? []) === $spec->productIds
            && (bool) ($coupon->rules['first_purchase_only'] ?? false) === $spec->firstPurchaseOnly && $coupon->expires_at?->equalTo(self::expiry($site, $spec->expiresInDays)) ? $coupon : null;
    }

    /**
     * Hasta cuándo sirve: el final del día, `$days` días después, con la hora de la tienda. Es el mismo instante en que ella deja de
     * recibirlo (`Commands\Handlers\CouponCreate`). Con el día en UTC (hasta la 0.84.0), uno creado de noche en Colombia duraba un día
     * más y el hub daba por vencido el saldo a favor cinco horas antes que la tienda.
     */
    private static function expiry(Site $site, int $days): CarbonImmutable
    {
        return CarbonImmutable::now($site->timezone ?: 'America/Bogota')->addDays(max(1, $days))->endOfDay()->startOfSecond()->utc();
    }

    public static function code(string $prefix): string
    {
        $suffix = '';
        for ($i = 0; $i < 8; $i++) {
            $suffix .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?: 'IGR');

        return mb_substr($prefix, 0, 12).'-'.$suffix;
    }
}
