<?php

declare(strict_types=1);

namespace App\Domain\Templates\Http;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\LiquidText;
use App\Domain\Templates\Support\SmsEstimate;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\EditRevision;
use App\Support\Html\EmailHtmlSanitizer;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;

/** JSON de una plantilla para la SPA. */
final class TemplatePresenter
{
    /**
     * `$wa` es la plantilla de Meta enlazada (nombre, estado de la revisión y motivo del rechazo) para decir en
     * palabras en qué va la aprobación; sin ella se busca (en la lista llega ya leída en una sola consulta).
     *
     * `$usage` dice en cuántas automatizaciones y campañas se usa (`TemplateUsage`, solo en la lista).
     *
     * `$next` es el cambio de una aprobada que Meta está revisando o rechazó (0.78.0).
     *
     * @param  array{name: string, status: string, rejected_reason: string|null, body?: string|null}|null  $wa
     * @param  array{flows: int, campaigns: int}|null  $usage
     * @param  array{name: string, status: string, rejected_reason: string|null, body?: string|null}|null  $next
     * @return array<string, mixed>
     */
    public static function summary(Template $t, ?array $wa = null, bool $lookup = true, ?array $usage = null, ?array $next = null): array
    {
        if ($lookup) {
            $wa ??= self::metaRow($t, $t->wa_template_id);
            $next ??= self::metaRow($t, $t->wa_next_template_id);
        }
        $reason = $wa['rejected_reason'] ?? null;
        $rejected = $wa !== null && strtoupper($wa['status']) === 'REJECTED';
        $nextRejected = $next !== null && strtoupper($next['status']) === 'REJECTED';

        return [
            'id' => $t->publicId(),
            'channel' => $t->channel,
            'name' => $t->name,
            'category' => $t->category,
            'subject' => $t->subject,
            // Lo que se ve bajo el nombre en la lista: el asunto, el inicio del SMS o la primera línea del WhatsApp.
            'excerpt' => match ($t->channel) {
                'sms' => mb_substr(trim((string) $t->body_text), 0, 120),
                'whatsapp' => self::firstLine(trim((string) $t->body_text) !== '' ? (string) $t->body_text : (string) ($wa['body'] ?? '')),
                default => $t->subject,
            },
            // El inicio del texto para la miniatura de la lista (0.61.0): varias líneas, sin cortar una variable.
            'preview' => match ($t->channel) {
                'sms' => self::previewOf((string) $t->body_text),
                'whatsapp' => self::previewOf(trim((string) $t->body_text) !== '' ? (string) $t->body_text : (string) ($wa['body'] ?? '')),
                default => $t->preheader !== null && $t->preheader !== '' ? self::previewOf((string) $t->preheader) : null,
            },
            'status' => $t->status,
            'library_key' => $t->library_key,
            // El mensaje de una campaña (0.62.0): `cmp_…`; null = una plantilla de Plantillas.
            'campaign_id' => $t->campaign_id !== null ? PrefixedId::encode(Campaign::ID_PREFIX, $t->campaign_id) : null,
            'wa_template_name' => $wa['name'] ?? null,
            // APPROVED, PENDING, REJECTED, PAUSED o DISABLED (Meta); null si no está enlazada.
            'wa_status' => $wa !== null ? strtoupper($wa['status']) : null,
            'wa_rejected_reason' => $reason,
            // El rechazo en palabras y qué cambiar (0.28.0, M2).
            'wa_rejected_text' => $rejected ? WhatsAppApproval::reason((string) $reason) : null,
            'wa_rejected_advice' => $rejected ? WhatsAppApproval::advice($reason) : null,
            // El cambio de una aprobada (0.78.0): mientras Meta lo revisa, o si lo rechazó, sigue saliendo la de antes.
            'wa_change' => $next === null ? null : [
                'status' => strtoupper($next['status']),
                'rejected_reason' => $next['rejected_reason'],
                'rejected_text' => $nextRejected ? WhatsAppApproval::reason((string) $next['rejected_reason']) : null,
                'rejected_advice' => $nextRejected ? WhatsAppApproval::advice($next['rejected_reason']) : null,
            ],
            'usage' => $usage,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /** @return array{name: string, status: string, rejected_reason: string|null, body: string|null}|null */
    private static function metaRow(Template $t, ?string $id): ?array
    {
        $row = $id === null ? null : DB::table('wa_templates')->where('workspace_id', $t->workspace_id)->where('id', $id)->first(['name', 'status', 'rejected_reason', 'components']);

        return $row === null ? null : self::waRow($row);
    }

    /** La huella de lo que se edita (0.78.0). En una escrita aquí, lo de Meta no cuenta: cambia solo cuando la aprueban. */
    public static function revision(Template $t): string
    {
        $written = $t->channel === 'whatsapp' && trim((string) $t->body_text) !== '';

        return EditRevision::of([$t->name, $t->category, $t->subject, $t->preheader, $t->body_mjml, $t->body_html, $t->editor_state, $t->body_text, $t->sms_allow_multipart, $t->wa_compose,
            ...($written ? [] : [$t->wa_template_id, $t->variables])]);
    }

    /**
     * Una fila de `wa_templates` para `summary` (con el cuerpo, para la primera línea de la lista).
     *
     * @return array{name: string, status: string, rejected_reason: string|null, body: string|null}
     */
    public static function waRow(\stdClass $row): array
    {
        $body = null;
        foreach ((array) json_decode((string) ($row->components ?? '[]'), true) as $component) {
            if (is_array($component) && strtoupper((string) ($component['type'] ?? '')) === 'BODY') {
                $body = (string) ($component['text'] ?? '');
            }
        }

        return [
            'name' => (string) $row->name,
            'status' => (string) $row->status,
            'rejected_reason' => $row->rejected_reason !== null ? (string) $row->rejected_reason : null,
            'body' => $body,
        ];
    }

    private static function previewOf(string $text): ?string
    {
        $text = trim($text);

        return $text === '' ? null : LiquidText::clip($text, 280);
    }

    private static function firstLine(string $text): ?string
    {
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            if (trim($line) !== '') {
                return mb_substr(trim($line), 0, 120);
            }
        }

        return null;
    }

    /**
     * @param  list<array{level: string, code: string, message: string}>  $checks
     * @return array<string, mixed>
     */
    public static function full(Template $t, array $checks): array
    {
        $workspace = $t->channel === 'sms' ? Workspace::query()->find($t->workspace_id) : null;

        return self::summary($t) + [
            'revision' => self::revision($t),
            'preheader' => $t->preheader,
            // Limpio también lo guardado antes de la 0.67.0 (seguridad E1).
            'body_mjml' => EmailHtmlSanitizer::clean($t->body_mjml),
            'body_html' => EmailHtmlSanitizer::clean($t->body_html),
            'body_text' => $t->body_text,
            'sms_allow_multipart' => $t->sms_allow_multipart,
            // Lo que el editor necesita para contar el peor caso igual que el hub (largo del enlace rastreado, de la
            // baja y del nombre del negocio).
            'sms_limits' => $workspace instanceof Workspace ? SmsEstimate::limits($workspace) : null,
            'editor_state' => EmailHtmlSanitizer::editorState($t->editor_state),
            'wa_template_id' => $t->wa_template_id,
            'variables' => $t->variables ?? (object) [],
            // Pie y botones del WhatsApp escrito en el editor (0.28.0); de la biblioteca si no se han tocado.
            'wa_compose' => $t->channel === 'whatsapp' ? SubmitWhatsAppTemplate::compose($t) : null,
            // ¿Hay número oficial (se envía a Meta) o solo uno no oficial (el texto sale tal cual)? `calls` (0.36.0): el
            // editor ofrece «Llamar por WhatsApp» y «Pedir permiso para llamar» (interruptor encendido y un número oficial
            // que recibe llamadas; nunca con solo WhatsApp no oficial).
            'wa_numbers' => $t->channel === 'whatsapp' ? [
                'official' => DB::table('channel_accounts')->where('workspace_id', $t->workspace_id)->where('channel', 'whatsapp')
                    ->where('provider', 'meta_cloud')->where('status', 'active')->exists(),
                'text_only' => WhatsAppApproval::textOnly((string) $t->workspace_id),
                'calls' => CallingAccount::offeredIn((string) $t->workspace_id),
            ] : null,
            'checks' => $checks,
        ];
    }
}
