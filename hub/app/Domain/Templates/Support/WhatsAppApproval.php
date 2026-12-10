<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use Illuminate\Support\Facades\DB;

/**
 * **La** respuesta a «¿esta plantilla de WhatsApp se puede enviar ya?» (0.26.1, revisión E3 y E4). Una plantilla de
 * WhatsApp siempre sale con la plantilla enlazada de Meta (`templates.wa_template_id` → `wa_templates`) y
 * `LiquidTemplateRenderer` la rechaza si Meta no la aprobó: cada envío quedaba `template_error`. Las campañas y las
 * automatizaciones lo preguntan antes de aprobar, programar, publicar o activar, con el motivo en palabras.
 *
 * Aplica a todos los proveedores: también el WhatsApp no oficial compone el texto desde la plantilla aprobada
 * (`WaTemplateText::degrade`) y la demo de validación deja sus plantillas aprobadas.
 */
final class WhatsAppApproval
{
    /** Sin plantilla de Meta enlazada. */
    public const NOT_LINKED = 'not_linked';

    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    public const PAUSED = 'paused';

    public const DISABLED = 'disabled';

    /** La plantilla no existe (o es de otro canal o espacio de trabajo). */
    public const MISSING = 'missing';

    /**
     * Null si la plantilla (ID interno o público `tpl_…`) se puede enviar; si no, el código y el motivo en palabras.
     *
     * @return array{code: string, message: string, name: string|null}|null
     */
    public static function issue(string $workspaceId, string $templateId): ?array
    {
        $id = self::decode($templateId);
        $template = DB::table('templates')->where('workspace_id', $workspaceId)->where('id', $id)->first(['name', 'channel', 'wa_template_id']);
        if ($template === null || (string) $template->channel !== 'whatsapp') {
            return ['code' => self::MISSING, 'message' => __('Esa plantilla de WhatsApp no existe.'), 'name' => null];
        }
        $name = (string) $template->name;
        $wa = $template->wa_template_id !== null
            ? DB::table('wa_templates')->where('workspace_id', $workspaceId)->where('id', $template->wa_template_id)->first(['name', 'status', 'rejected_reason'])
            : null;
        if ($wa === null) {
            return [
                'code' => self::NOT_LINKED,
                'message' => __('La plantilla «:name» todavía no tiene su versión aprobada por Meta: envíala a revisión o elige una aprobada.', ['name' => $name]),
                'name' => $name,
            ];
        }

        return self::fromStatus((string) $wa->status, $name, $wa->rejected_reason !== null ? (string) $wa->rejected_reason : null);
    }

    /**
     * El motivo según el estado de Meta (null si está aprobada).
     *
     * @return array{code: string, message: string, name: string|null}|null
     */
    public static function fromStatus(string $status, string $name, ?string $rejectedReason = null): ?array
    {
        return match (strtoupper($status)) {
            'APPROVED' => null,
            'PENDING', 'IN_APPEAL' => [
                'code' => self::PENDING,
                'message' => __('Meta todavía está revisando la plantilla «:name». Suele tardar unos minutos; podrás seguir cuando la apruebe.', ['name' => $name]),
                'name' => $name,
            ],
            'REJECTED' => [
                'code' => self::REJECTED,
                'message' => $rejectedReason !== null && $rejectedReason !== ''
                    ? __('Meta rechazó la plantilla «:name» (:reason). Corrígela y vuelve a enviarla, o elige otra aprobada.', ['name' => $name, 'reason' => self::reason($rejectedReason)])
                    : __('Meta rechazó la plantilla «:name». Corrígela y vuelve a enviarla, o elige otra aprobada.', ['name' => $name]),
                'name' => $name,
            ],
            'PAUSED' => [
                'code' => self::PAUSED,
                'message' => __('Meta pausó la plantilla «:name» por quejas o baja calidad. Elige otra aprobada mientras tanto.', ['name' => $name]),
                'name' => $name,
            ],
            default => [
                'code' => self::DISABLED,
                'message' => __('Meta desactivó la plantilla «:name» y ya no se puede enviar. Elige otra aprobada.', ['name' => $name]),
                'name' => $name,
            ],
        };
    }

    /** El motivo de rechazo de Meta en palabras (los códigos más comunes; el resto, tal cual). */
    public static function reason(string $code): string
    {
        return match (strtoupper($code)) {
            'INCORRECT_CATEGORY' => __('la categoría no corresponde al contenido'),
            'INVALID_FORMAT' => __('el formato no es válido'),
            'ABUSIVE_CONTENT' => __('el contenido no cumple las políticas'),
            'PROMOTIONAL' => __('tiene contenido promocional en una plantilla que no es de marketing'),
            'TAG_CONTENT_MISMATCH' => __('el contenido no coincide con la categoría'),
            'SCAM' => __('Meta lo consideró engañoso'),
            default => $code,
        };
    }

    /** Acepta el ID público (`tpl_…`) o el ULID. */
    private static function decode(string $id): string
    {
        $pos = strrpos($id, '_');

        return strtoupper($pos === false ? $id : substr($id, $pos + 1));
    }
}
