<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Messaging\Support\WaTemplateChat;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Templates\Support\WhatsAppApproval;
use Illuminate\Support\Facades\DB;

/**
 * Las plantillas que el constructor de flujos ofrece en los pasos de envío, con lo que el paso muestra del mensaje
 * (M3 de la revisión de diciembre): el texto de WhatsApp o SMS con sus variables Liquid (el panel las pone en
 * palabras), el asunto y la primera línea del correo, y el estado de Meta de las de WhatsApp enlazadas.
 *
 * Una plantilla de WhatsApp enlazada sin texto propio toma el cuerpo de la aprobada en Meta, con cada `{{n}}`
 * cambiado por la expresión que lo llena (`templates.variables.body`). Se lee la tabla `templates` directamente
 * como en `TemplateRef`: la gestiona M08. Pocas consultas en total, sin importar cuántas plantillas haya.
 */
final class TemplatePreview
{
    /** Largo máximo del texto que viaja al constructor: el paso muestra dos líneas y el panel la burbuja. */
    public const MAX = 600;

    /**
     * @param  list<string>|null  $ids  solo esas (ULID); null, todas
     * @return list<array{id: string, name: string, channel: string, category: string, library_key: string|null, status: string,
     *     subject: string|null, preview: string|null, wa_status: string|null, wa_rejected_reason: string|null, chat_fits: bool|null, about: list<string>, needs: list<string>}>
     */
    public static function options(string $workspaceId, ?array $ids = null): array
    {
        $rows = DB::table('templates')->where('workspace_id', $workspaceId)->whereNull('campaign_id')->where('status', '!=', 'archived')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')
            ->get(['id', 'name', 'channel', 'category', 'library_key', 'status', 'subject', 'preheader', 'body_text', 'body_html', 'variables', 'wa_template_id']);
        $waIds = $rows->pluck('wa_template_id')->filter()->unique()->values()->all();
        $wa = $waIds === [] ? collect() : DB::table('wa_templates')->where('workspace_id', $workspaceId)->whereIn('id', $waIds)
            ->get(['id', 'status', 'rejected_reason', 'components'])->keyBy('id');

        $needs = TemplateNeeds::forWorkspace($workspaceId, $ids);
        $out = [];
        foreach ($rows as $t) {
            $linked = $t->wa_template_id !== null ? $wa->get((string) $t->wa_template_id) : null;
            $out[] = [
                'id' => TemplateRef::encode((string) $t->id),
                'name' => (string) $t->name,
                'channel' => (string) $t->channel,
                'category' => (string) $t->category,
                'library_key' => $t->library_key !== null ? (string) $t->library_key : null,
                'status' => (string) $t->status,
                'subject' => $t->channel === 'email' && is_string($t->subject) && trim($t->subject) !== '' ? self::cut($t->subject, 200) : null,
                'preview' => self::text($t, $linked),
                'wa_status' => $linked !== null ? strtoupper((string) $linked->status) : null,
                'wa_rejected_reason' => $linked !== null && $linked->rejected_reason !== null ? WhatsAppApproval::reason((string) $linked->rejected_reason) : null,
                // Si con el chat abierto puede salir como mensaje del chat (0.94.0); null: todavía no se sabe cómo quedó en Meta.
                'chat_fits' => $linked !== null ? self::chatFits($linked) : null,
                // De qué habla y qué necesita (0.84.0): el paso ofrece primero las que sirven para como empieza la automatización.
                'about' => $needs[(string) $t->id]['about'] ?? [],
                'needs' => $needs[(string) $t->id]['needs'] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Lo mismo de un mensaje que todavía no se guarda (0.89.0): el que una mejora propone.
     *
     * @return array{id: string, name: string, channel: string, category: string, library_key: string|null, status: string,
     *     subject: string|null, preview: string|null, wa_status: string|null, wa_rejected_reason: string|null, chat_fits: bool|null, about: list<string>, needs: list<string>}
     */
    public static function unsaved(string $id, Template $template): array
    {
        $row = (object) $template->only(['channel', 'preheader', 'body_html', 'body_text']);

        return [
            'id' => $id, 'name' => $template->name, 'channel' => $template->channel, 'category' => $template->category, 'library_key' => $template->library_key, 'status' => $template->status,
            'subject' => $template->channel === 'email' && trim((string) $template->subject) !== '' ? self::cut((string) $template->subject, 200) : null, 'preview' => self::text($row, null),
            'wa_status' => null, 'wa_rejected_reason' => null, 'chat_fits' => null, 'about' => [], 'needs' => [],
        ];
    }

    private static function text(\stdClass $t, ?\stdClass $linked): ?string
    {
        if ($t->channel === 'email') {
            $pre = is_string($t->preheader) ? trim($t->preheader) : '';

            return $pre !== '' ? self::cut($pre) : (is_string($t->body_html) ? self::plain($t->body_html) : null);
        }
        $own = is_string($t->body_text) ? trim($t->body_text) : '';
        if ($own !== '' || $t->channel !== 'whatsapp' || $linked === null) {
            return $own !== '' ? self::cut($own) : null;
        }

        return self::fromMeta($linked, is_string($t->variables) ? json_decode($t->variables, true) : null);
    }

    private static function chatFits(\stdClass $linked): bool
    {
        $components = is_string($linked->components) ? json_decode($linked->components, true) : null;

        return is_array($components) && WaTemplateChat::fits(array_values(array_filter($components, 'is_array')));
    }

    /** El cuerpo de la aprobada en Meta con cada `{{n}}` cambiado por la expresión Liquid que lo llena. */
    private static function fromMeta(\stdClass $linked, mixed $variables): ?string
    {
        $components = is_string($linked->components) ? json_decode($linked->components, true) : null;
        $body = null;
        foreach (is_array($components) ? $components : [] as $c) {
            if (is_array($c) && strtoupper((string) ($c['type'] ?? '')) === 'BODY' && is_string($c['text'] ?? null)) {
                $body = $c['text'];
            }
        }
        if ($body === null || trim($body) === '') {
            return null;
        }
        $map = is_array($variables) && is_array($variables['body'] ?? null) ? $variables['body'] : [];
        $text = (string) preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', function (array $m) use ($map): string {
            $expr = $map[$m[1]] ?? $map[(int) $m[1]] ?? null;

            return is_string($expr) && trim($expr) !== '' ? $expr : $m[0];
        }, $body);

        return self::cut(trim($text));
    }

    /** Texto plano del correo (sin la cabeza ni los estilos), para la primera línea. */
    private static function plain(string $html): ?string
    {
        $html = (string) preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = (string) preg_replace('#<!--.*?-->#s', ' ', $html);
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(br|/p|/div|/h\d|/td|/li)\b[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_values(array_filter(array_map(fn (string $l) => trim((string) preg_replace('/[ \t\x{00a0}]+/u', ' ', $l)), explode("\n", $text)), fn (string $l) => $l !== ''));

        return $lines === [] ? null : self::cut(implode("\n", array_slice($lines, 0, 8)));
    }

    private static function cut(string $text, int $max = self::MAX): string
    {
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }
}
