<?php

declare(strict_types=1);

namespace App\Domain\Platform\Actions;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Cuenta para el revisor (0.44.1, docs/guia-apps-oauth.md §1.6): quita a una persona la exigencia de la verificación en
 * dos pasos durante `days` días (1 a `TwoFactorRequirement::REVIEW_MAX_DAYS`), para que quien revisa la app en Meta o
 * Google entre con usuario y contraseña. Con `days` null la quita y se le vuelve a pedir enseguida. Nunca a quien
 * administra la plataforma (`refused`). Queda en el registro de actividad (`platform.review_access_granted` y
 * `platform.review_access_removed`), sin datos de la persona: solo los días y la fecha.
 */
final class SetReviewAccess
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @throws InvalidArgumentException si la persona administra la plataforma o los días no están en el rango */
    public function handle(User $target, ?int $days, User $actor): ?CarbonImmutable
    {
        if ((bool) ($target->getAttributes()['is_platform_admin'] ?? false)) {
            throw new InvalidArgumentException('platform_admin');
        }
        if ($days !== null && ($days < 1 || $days > TwoFactorRequirement::REVIEW_MAX_DAYS)) {
            throw new InvalidArgumentException('days');
        }
        $until = $days === null ? null : CarbonImmutable::now()->addDays($days);
        $target->forceFill(['two_factor_exempt_until' => $until])->save();
        $this->audit->handle(
            $until === null ? 'platform.review_access_removed' : 'platform.review_access_granted',
            $target,
            $until === null ? [] : ['days' => $days, 'until' => $until->toIso8601String()],
            null,
            null,
            $actor->id,
        );

        return $until;
    }
}
