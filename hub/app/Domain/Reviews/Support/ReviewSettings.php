<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Ajustes de reseñas de un espacio de trabajo (`workspaces.settings.reviews`).
 *
 * - `request`: solicitud automática. `trigger` (order.completed o order.paid),
 *   `days` por defecto y `category_days` por categoría de la tienda (gana la
 *   mayor del pedido), `channels` en orden de preferencia (WhatsApp → correo),
 *   las plantillas, `skip_reviewed` y la clase legal del mensaje (`kind`:
 *   marketing por defecto; reclasificarlo exige `reclassify_reason`, que queda
 *   en la auditoría, cumplimiento.md §4.1).
 * - `moderation.mode`: `manual` (todas pasan por la cola) o `auto` (se publican
 *   las que no tienen banderas, con cualquier calificación).
 * - `google_review_url`: enlace directo para pedir la reseña en Google Business
 *   Profile. Se ofrece a todos por igual, sin filtrar por la calificación.
 * - `publish_to_store`: publicar en WooCommerce las aprobadas (review.publish).
 * - `storefront` (0.34.0, revisión de módulos W10): `ai_summary` muestra «Lo que dicen los clientes» (el resumen con IA
 *   de `RefreshProductReviewSummaries`) en la ficha y `write` el botón «Escribir reseña» (`/r/escribir/{clave}`). Los
 *   dos encendidos de fábrica.
 * - `qa` (0.56.0, modulos.md M15): `enabled` muestra las preguntas y respuestas publicadas en la ficha (pestaña
 *   «Preguntas frecuentes» del plugin 0.1.19, `product_qa` de `/v1/s/config`). Encendido de fábrica.
 * - `google_feed` (0.56.0): el feed de reseñas para Google Shopping (`GoogleReviewsFeed`). No es parte de lo que edita
 *   `PUT reviews/settings`: tiene sus propias rutas y `save()` lo conserva.
 *
 * @phpstan-type Settings array{request: array{enabled: bool, trigger: string, days: int, category_days: list<array{category_id: string, days: int}>, channels: list<string>, email_template_id: string|null, whatsapp_template_id: string|null, sms_template_id: string|null, skip_reviewed: bool, kind: string, reclassify_reason: string|null, link_days: int}, moderation: array{mode: string}, google_review_url: string|null, publish_to_store: bool, reply_author: string|null, storefront: array{ai_summary: bool, write: bool}, qa: array{enabled: bool}}
 */
final class ReviewSettings
{
    public const CHANNELS = ['whatsapp', 'email', 'sms'];

    /** Claves de `settings.reviews` con sus propias rutas: `save()` las conserva si no vienen. */
    public const PRESERVED = ['google_feed'];

    /** @return Settings */
    public static function defaults(): array
    {
        return [
            'request' => [
                'enabled' => false,
                'trigger' => 'completed',
                'days' => 7,
                'category_days' => [],
                'channels' => ['whatsapp', 'email'],
                'email_template_id' => null,
                'whatsapp_template_id' => null,
                'sms_template_id' => null,
                'skip_reviewed' => true,
                'kind' => 'marketing',
                'reclassify_reason' => null,
                'link_days' => 60,
            ],
            'moderation' => ['mode' => 'manual'],
            'google_review_url' => null,
            'publish_to_store' => true,
            'reply_author' => null,
            'storefront' => ['ai_summary' => true, 'write' => true],
            'qa' => ['enabled' => true],
        ];
    }

    /** @return Settings */
    public static function for(Workspace $workspace): array
    {
        $stored = $workspace->setting('reviews', []);
        $stored = is_array($stored) ? $stored : [];
        $d = self::defaults();
        $r = is_array($stored['request'] ?? null) ? $stored['request'] : [];

        $channels = array_values(array_filter(array_map('strval', (array) ($r['channels'] ?? $d['request']['channels'])), fn ($c) => in_array($c, self::CHANNELS, true)));
        $categoryDays = [];
        foreach ((array) ($r['category_days'] ?? []) as $row) {
            if (is_array($row) && is_scalar($row['category_id'] ?? null) && (string) $row['category_id'] !== '') {
                $categoryDays[] = ['category_id' => (string) $row['category_id'], 'days' => self::days($row['days'] ?? null, $d['request']['days'])];
            }
        }
        $kind = in_array($r['kind'] ?? null, ['marketing', 'utility'], true) ? (string) $r['kind'] : 'marketing';
        $storefront = is_array($stored['storefront'] ?? null) ? $stored['storefront'] : [];
        $qa = is_array($stored['qa'] ?? null) ? $stored['qa'] : [];

        return [
            'request' => [
                'enabled' => (bool) ($r['enabled'] ?? $d['request']['enabled']),
                'trigger' => in_array($r['trigger'] ?? null, ['completed', 'paid'], true) ? (string) $r['trigger'] : 'completed',
                'days' => self::days($r['days'] ?? null, $d['request']['days']),
                'category_days' => $categoryDays,
                'channels' => $channels === [] ? $d['request']['channels'] : array_values(array_unique($channels)),
                'email_template_id' => self::str($r['email_template_id'] ?? null),
                'whatsapp_template_id' => self::str($r['whatsapp_template_id'] ?? null),
                'sms_template_id' => self::str($r['sms_template_id'] ?? null),
                'skip_reviewed' => (bool) ($r['skip_reviewed'] ?? true),
                'kind' => $kind,
                'reclassify_reason' => $kind === 'marketing' ? null : self::str($r['reclassify_reason'] ?? null),
                'link_days' => max(7, min(180, (int) ($r['link_days'] ?? $d['request']['link_days']))),
            ],
            'moderation' => ['mode' => ($stored['moderation']['mode'] ?? null) === 'auto' ? 'auto' : 'manual'],
            'google_review_url' => self::str($stored['google_review_url'] ?? null),
            'publish_to_store' => (bool) ($stored['publish_to_store'] ?? true),
            'reply_author' => self::str($stored['reply_author'] ?? null),
            'storefront' => [
                'ai_summary' => (bool) ($storefront['ai_summary'] ?? true),
                'write' => (bool) ($storefront['write'] ?? true),
            ],
            'qa' => ['enabled' => (bool) ($qa['enabled'] ?? true)],
        ];
    }

    /**
     * Guarda los ajustes con la fila del espacio de trabajo bloqueada (otros
     * módulos escriben en el mismo JSON de `settings`). Lo que no viene en
     * `$reviews` y tiene su propio dueño (`PRESERVED`: el feed de Google) se
     * conserva.
     *
     * @param  array<string, mixed>  $reviews
     */
    public static function save(Workspace $workspace, array $reviews): void
    {
        DB::transaction(function () use ($workspace, $reviews): void {
            /** @var Workspace $locked */
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $before = is_array($settings['reviews'] ?? null) ? $settings['reviews'] : [];
            foreach (self::PRESERVED as $key) {
                if (! array_key_exists($key, $reviews) && array_key_exists($key, $before)) {
                    $reviews[$key] = $before[$key];
                }
            }
            $settings['reviews'] = $reviews;
            $locked->forceFill(['settings' => $settings])->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Días de espera para un pedido: el mayor de sus categorías configuradas, o el
     * valor por defecto.
     *
     * @param  list<string>  $categoryIds
     * @param  array{days: int, category_days: list<array{category_id: string, days: int}>}  $request
     */
    public static function daysFor(array $categoryIds, array $request): int
    {
        $days = null;
        foreach ($request['category_days'] as $row) {
            if (in_array($row['category_id'], $categoryIds, true)) {
                $days = max($days ?? 0, $row['days']);
            }
        }

        return $days ?? $request['days'];
    }

    private static function days(mixed $value, int $default): int
    {
        return is_numeric($value) ? max(0, min(120, (int) $value)) : $default;
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
