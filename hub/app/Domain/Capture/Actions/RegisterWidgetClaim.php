<?php

declare(strict_types=1);

namespace App\Domain\Capture\Actions;

use App\Domain\Capture\Models\WidgetWaClaim;
use App\Domain\Capture\Support\WidgetClaimCode;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Sites\Models\Site;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Registra un toque a «Recíbelo por WhatsApp» (0.30.0, W3; api-connector.md §8.3) antes de que la persona escriba:
 * el código del mensaje prellenado con el widget, la variante, el navegador, la página y el código de referido. Cuando
 * llega el mensaje con ese código, `WidgetClaimInbound` entrega el cupón en el chat. Repetir el mismo código del mismo
 * widget no cambia nada; el de otro widget responde `409`. Debe correr dentro del contexto del espacio de trabajo.
 */
final class RegisterWidgetClaim
{
    /**
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>} código HTTP y cuerpo
     */
    public function handle(Site $site, OnsiteWidget $widget, array $body): array
    {
        $code = is_string($body['code'] ?? null) ? strtoupper($body['code']) : '';
        if (! WidgetClaimCode::valid($code)) {
            return [422, ['ok' => false, 'error' => 'invalid_code']];
        }
        if (! WidgetSchema::claimEnabled($widget)) {
            return [404, ['ok' => false, 'error' => 'unknown_widget']];
        }
        $existing = WidgetWaClaim::query()->where('code', $code)->first();
        if ($existing !== null) {
            return $existing->widget_id === $widget->id ? [202, ['ok' => true]] : [409, ['ok' => false, 'error' => 'code_taken']];
        }
        $variant = WidgetSchema::variant($widget, is_string($body['variant'] ?? null) ? $body['variant'] : null)['key'];
        $referral = $body['referral_code'] ?? null;
        try {
            WidgetWaClaim::query()->create([
                'widget_id' => $widget->id,
                'site_id' => $site->id,
                'variant' => mb_substr($variant, 0, 8),
                'code' => $code,
                'anonymous_id' => is_string($body['anonymous_id'] ?? null) && $body['anonymous_id'] !== '' ? mb_substr($body['anonymous_id'], 0, 64) : null,
                'page_url' => is_string($body['page_url'] ?? null) && preg_match('#^https?://#i', $body['page_url']) === 1 ? mb_substr($body['page_url'], 0, 500) : null,
                'referral_code' => is_string($referral) && preg_match('/^[A-Za-z0-9_-]{3,32}$/', $referral) === 1 ? $referral : null,
                'status' => 'pending',
                'created_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Dos toques con el mismo código a la vez: el primero ganó.
        }

        return [202, ['ok' => true]];
    }
}
