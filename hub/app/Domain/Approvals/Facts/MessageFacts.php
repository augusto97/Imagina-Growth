<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Facts;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;

/**
 * Lo que dice de verdad el mensaje de una campaña (0.94.0), con sus variables sin llenar: es lo que se muestra y lo que cuenta para saber si
 * algo cambió. Va por lo que se lee y no por identificadores: mandar el mismo texto a Meta, que lo apruebe o que le ponga otro nombre no
 * cambia nada.
 *
 * Un WhatsApp enlazado con Meta sale con la versión de Meta (`WhatsAppSender::version`), así que esa es la que vale. `unsent` dice si el texto
 * escrito aquí es otro: ese cambio todavía no se mandó y saldría el de antes.
 *
 * @phpstan-type Button array{type: string, text: string, to: string|null}
 * @phpstan-type Message array{kind: string, subject?: string, preheader?: string, html?: string, header?: array{type: string, value: string}|null, text: string, footer?: string|null, buttons?: list<Button>, asks_to_call?: bool}
 */
final class MessageFacts
{
    /** @return Message|null null si el mensaje ya no existe */
    public static function of(Campaign $campaign, ?Template $template): ?array
    {
        if ($template === null) {
            return null;
        }

        return match ($template->channel) {
            'email' => ['kind' => 'email', 'subject' => self::line($template->subject), 'preheader' => self::line($template->preheader),
                'html' => trim((string) $template->body_html), 'text' => self::text($template->body_text)],
            'whatsapp' => self::whatsapp($campaign, $template),
            default => ['kind' => 'sms', 'text' => self::text($template->body_text)],
        };
    }

    /**
     * ¿El texto de aquí es otro que el de Meta? Entonces saldría el de Meta: hay que mandar el cambio antes de pedir nada. El encabezado no se
     * escribe aquí; el pie y los botones cuentan si pasó por el editor.
     */
    public static function unsent(Campaign $campaign, Template $template): bool
    {
        if ($template->channel !== 'whatsapp' || trim((string) $template->body_text) === '' || ($meta = self::version($campaign, $template)) === null) {
            return false;
        }

        $mine = array_flip($template->wa_compose === null ? ['text'] : ['text', 'footer', 'buttons']);

        return array_intersect_key(self::fromMeta($meta, $template->variables ?? []), $mine) !== array_intersect_key(self::written($template), $mine);
    }

    /** @return Message */
    private static function whatsapp(Campaign $campaign, Template $template): array
    {
        $meta = self::version($campaign, $template);

        return $meta !== null ? self::fromMeta($meta, $template->variables ?? []) : self::written($template);
    }

    /** La versión de Meta que sale: la del número elegido o la enlazada. */
    private static function version(Campaign $campaign, Template $template): ?WaTemplate
    {
        if ($template->wa_template_id === null) {
            return null;
        }
        $account = $campaign->channel_account_id !== null ? ChannelAccount::query()->find($campaign->channel_account_id) : null;
        $meta = ($account !== null ? (new WhatsAppSender((string) $campaign->workspace_id))->version($account, $template->id) : null)
            ?? WaTemplate::query()->find($template->wa_template_id);

        return $meta === null || (array) $meta->components === [] ? null : $meta; // sin contenido guardado, vale lo escrito aquí
    }

    /** @return Message lo escrito en el editor */
    private static function written(Template $template): array
    {
        $compose = SubmitWhatsAppTemplate::compose($template);

        return ['kind' => 'whatsapp', 'header' => null, 'text' => self::text($template->body_text), 'footer' => self::line($compose['footer']) ?: null,
            'buttons' => array_map(fn (array $b): array => ['type' => $b['type'], 'text' => self::line($b['text']), 'to' => $b['type'] === 'URL' ? self::expressions((string) ($b['url'] ?? '')) : null], $compose['buttons']),
            ...($compose['call_permission'] ? ['asks_to_call' => true] : [])];
    }

    /**
     * @param  array<string, mixed>  $mapping  `templates.variables`
     * @return Message lo que Meta tiene, con cada `{{1}}` cambiado por el dato que lleva
     */
    private static function fromMeta(WaTemplate $meta, array $mapping): array
    {
        $fill = function (string $text, string $part) use ($mapping): string {
            $values = is_array($mapping[$part] ?? null) ? $mapping[$part] : [];

            return (string) preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', fn (array $m): string => is_string($values[$m[1]] ?? null) ? $values[$m[1]] : $m[0], $text);
        };
        $out = ['kind' => 'whatsapp', 'header' => null, 'text' => '', 'footer' => null, 'buttons' => []];
        $asks = false;
        foreach ($meta->components as $component) {
            switch (strtoupper((string) ($component['type'] ?? ''))) {
                case 'HEADER':
                    $format = strtolower((string) ($component['format'] ?? 'text'));
                    $value = $format === 'text' ? self::text($fill((string) ($component['text'] ?? ''), 'header')) : self::expressions(is_string($mapping['header_media'] ?? null) ? $mapping['header_media'] : '');
                    $out['header'] = $format !== 'text' || $value !== '' ? ['type' => $format, 'value' => $value] : null;
                    break;
                case 'BODY':
                    $out['text'] = self::text($fill((string) ($component['text'] ?? ''), 'body'));
                    break;
                case 'FOOTER':
                    $out['footer'] = self::line((string) ($component['text'] ?? '')) ?: null;
                    break;
                case 'BUTTONS':
                    foreach (array_values((array) ($component['buttons'] ?? [])) as $i => $button) {
                        $out['buttons'][] = self::button((array) $button, is_string($mapping['buttons'][(string) $i] ?? null) ? $mapping['buttons'][(string) $i] : null);
                    }
                    break;
                case 'CALL_PERMISSION_REQUEST':
                    $asks = true;
                    break;
            }
        }

        return $out + ($asks ? ['asks_to_call' => true] : []);
    }

    /**
     * @param  array<string, mixed>  $button
     * @return Button
     */
    private static function button(array $button, ?string $value): array
    {
        $type = strtoupper((string) ($button['type'] ?? ''));
        $url = (string) ($button['url'] ?? '');
        $to = match ($type) {
            // Un enlace rastreado es `…/c/{{1}}`: a donde lleva está en el dato del botón.
            'URL' => $value !== null && preg_match('#/c/\{\{\s*1\s*\}\}$#', $url) === 1 ? $value : (string) preg_replace('/\{\{\s*[A-Za-z0-9_]+\s*\}\}/', $value ?? '', $url),
            'PHONE_NUMBER' => (string) ($button['phone_number'] ?? ''),
            'COPY_CODE' => $value ?? '',
            default => null,
        };

        return ['type' => $type, 'text' => self::line((string) ($button['text'] ?? '')), 'to' => $to === null ? null : self::expressions($to)];
    }

    /** Un texto de varias líneas, sin espacios que nadie ve. */
    private static function text(?string $value): string
    {
        return trim((string) preg_replace('/[ \t]+$/m', '', self::expressions(str_replace(["\r\n", "\r"], "\n", (string) $value))));
    }

    private static function line(?string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::expressions((string) $value)));
    }

    /** `{{contacto.nombre}}` y `{{ contacto.nombre }}` son lo mismo. */
    private static function expressions(string $value): string
    {
        return (string) preg_replace('/\{\{\s*(.+?)\s*\}\}/s', '{{ $1 }}', trim($value));
    }
}
