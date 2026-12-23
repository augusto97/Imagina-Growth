<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WhatsAppSender;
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

    /** Está en la cuenta de Meta de otro número, no en la del que va a enviar (0.77.0). */
    public const OTHER_NUMBER = 'other_number';

    /** El número elegido ya no está conectado (0.77.0). */
    public const NUMBER_GONE = 'number_gone';

    /** Lo que Meta o el negocio pueden arreglar sin tocar la automatización: sus mensajes esperan (0.84.0, `SendHandler`). */
    public const CAN_RECOVER = [self::PENDING, self::REJECTED, self::PAUSED, self::DISABLED, self::NOT_LINKED, self::OTHER_NUMBER];

    /**
     * Null si la plantilla (ID interno o público `tpl_…`) se puede enviar; si no, el código y el motivo en palabras. Con
     * `$accountId` (ID interno o público del número elegido, 0.77.0), tiene que estar aprobada en ese número; sin él, en
     * alguno de los conectados.
     *
     * @return array{code: string, message: string, name: string|null}|null
     */
    public static function issue(string $workspaceId, string $templateId, ?string $accountId = null): ?array
    {
        $id = self::decode($templateId);
        $template = DB::table('templates')->where('workspace_id', $workspaceId)->where('id', $id)->first(['name', 'channel', 'wa_template_id', 'body_text']);
        if ($template === null || (string) $template->channel !== 'whatsapp') {
            return ['code' => self::MISSING, 'message' => __('Esa plantilla de WhatsApp no existe.'), 'name' => null];
        }
        $name = (string) $template->name;
        if ($template->wa_template_id === null && trim((string) $template->body_text) !== '' && self::textOnly($workspaceId)) {
            // Solo WhatsApp no oficial: sin Meta de por medio, el texto escrito en el editor ya se puede enviar (0.28.0).
            return null;
        }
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

        $sender = new WhatsAppSender($workspaceId);
        if ($accountId !== null) {
            return self::numberIssue($sender, self::decode($accountId), $id, $name);
        }
        $issue = self::fromStatus((string) $wa->status, $name, $wa->rejected_reason !== null ? (string) $wa->rejected_reason : null);
        $numbers = $sender->numbers();
        foreach ($numbers as $number) {
            if ($sender->sends($number, $id)) {
                return null;
            }
        }
        if ($issue !== null || $numbers === []) {
            return $issue;
        }

        // Aprobada, pero en la cuenta de un número que ya no está: ninguno de los conectados la puede enviar.
        return ['code' => self::OTHER_NUMBER, 'name' => $name,
            'message' => __('La plantilla «:name» está aprobada en otro número, que ya no está conectado. Envíala a revisión con tu número de ahora o elige otra.', ['name' => $name])];
    }

    /**
     * Lo que impide enviarla desde el número elegido, o null.
     *
     * @return array{code: string, message: string, name: string|null}|null
     */
    private static function numberIssue(WhatsAppSender $sender, string $accountId, string $templateId, string $name): ?array
    {
        $numbers = $sender->numbers();
        $number = array_values(array_filter($numbers, fn (ChannelAccount $a): bool => $a->id === $accountId))[0] ?? null;
        if ($number === null) {
            return ['code' => self::NUMBER_GONE, 'message' => __('El número de WhatsApp que elegiste ya no está conectado: elige otro o déjalo en automático.'), 'name' => $name];
        }
        $version = $sender->version($number, $templateId);
        if ($version !== null) {
            return self::fromStatus($version->status, $name, $version->rejected_reason);
        }
        $other = array_values(array_filter($numbers, fn (ChannelAccount $a): bool => $sender->sends($a, $templateId)))[0] ?? null;

        return ['code' => self::OTHER_NUMBER, 'name' => $name, 'message' => $other !== null
            ? __('La plantilla «:name» está aprobada en «:other», no en «:number». Cambia el número, elige otra plantilla o envíala a revisión con este.', ['name' => $name, 'other' => $other->display_name, 'number' => $number->display_name])
            : __('La plantilla «:name» no está aprobada en «:number». Envíala a revisión con este número o elige otra.', ['name' => $name, 'number' => $number->display_name])];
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
            'ARCHIVED' => [
                'code' => self::DISABLED,
                'message' => __('Meta archivó la plantilla «:name» porque no se usó en mucho tiempo. Restáurala en el administrador de WhatsApp de Meta o elige otra aprobada.', ['name' => $name]),
                'name' => $name,
            ],
            default => [
                'code' => self::DISABLED,
                'message' => __('Meta desactivó la plantilla «:name» y ya no se puede enviar. Elige otra aprobada.', ['name' => $name]),
                'name' => $name,
            ],
        };
    }

    /**
     * ¿El negocio solo escribe por números sin plantillas de Meta (Imagina Whats, Zender, el de la demostración)? Tiene
     * uno activo y ninguno que mande plantillas (`ChannelCapabilities::$templates`): entonces una plantilla de WhatsApp
     * escrita en el editor sale como texto sin pasar por Meta (`LiquidTemplateRenderer` la compone con `body_text`).
     * Con un número oficial de Meta, siempre hace falta la aprobada.
     */
    public static function textOnly(string $workspaceId): bool
    {
        $providers = DB::table('channel_accounts')->where('workspace_id', $workspaceId)->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)
            ->distinct()->pluck('provider')->map(fn ($p) => (string) $p)->all();
        if ($providers === []) {
            return false;
        }
        $registry = app(DriverRegistry::class);
        foreach ($providers as $provider) {
            if (! isset(DriverRegistry::PROVIDERS[$provider]) || $registry->for($provider)->capabilities()->templates) {
                return false;
            }
        }

        return true;
    }

    /**
     * Qué cambiar para que Meta la apruebe, según el motivo del rechazo (0.28.0, M2); null si no hay un consejo.
     */
    public static function advice(?string $code): ?string
    {
        $advice = self::adviceFor(strtoupper((string) $code));

        return $advice !== '' ? $advice : null;
    }

    private static function adviceFor(string $code): string
    {
        return match ($code) {
            'INCORRECT_CATEGORY', 'TAG_CONTENT_MISMATCH' => __('Si el mensaje invita a comprar, elige «Marketing»; si solo informa algo que la persona pidió (su pedido, su cita), quita lo promocional y déjala en «Utilidad».'),
            'PROMOTIONAL' => __('Quita descuentos, ofertas y llamados a comprar, o cámbiala a «Marketing».'),
            'INVALID_FORMAT' => __('Revisa que no empiece ni termine con un dato, que no haya dos datos seguidos y que no tenga demasiados datos para lo corto del texto.'),
            'ABUSIVE_CONTENT', 'SCAM' => __('Escribe el mensaje más claro y directo: quién escribe, por qué y qué puede hacer la persona, sin promesas exageradas.'),
            default => '',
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
            'INVALID_MEDIA', 'INVALID_HEADER' => __('el encabezado no es válido'),
            'NONE', '' => __('Meta no dio el motivo'),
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
