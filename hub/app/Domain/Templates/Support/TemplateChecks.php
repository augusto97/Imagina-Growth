<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Messaging\Support\SmsText;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Queries\EmailCatalog;
use App\Domain\Templates\Rendering\WhatsAppComponents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Text\PendingMarks;
use Illuminate\Support\Facades\DB;

/**
 * Revisiones de una plantilla para el editor (modulos.md M08, cumplimiento.md §8):
 * `error` impide marcarla lista; `warning` solo avisa.
 *
 * - Correo de marketing: pie legal con quién envía, dirección o contacto, el
 *   motivo y el enlace de baja (`{{ enlaces.baja }}`); asunto presente y corto; ningún texto de muestra (`SampleTexts`, 0.84.0).
 * - SMS: que en el peor caso (variables a su largo máximo, SmsEstimate) quepa en un mensaje, o en dos si la
 *   plantilla lo permite; qué letra lo pasa a UCS-2 y, en marketing, cómo darse de baja.
 * - WhatsApp: plantilla aprobada y cada parámetro con su variable.
 * - Carrusel de productos (`catalogo.*`, 0.34.0): avisa si no hay tienda o si una lista está vacía hoy.
 */
final class TemplateChecks
{
    /** El largo del asunto y del preencabezado antes de que se corten en la bandeja de entrada. */
    public const SUBJECT_MAX = 80;

    public const PREHEADER_MAX = 120;

    /** Cada variable cuenta como un nombre corto al medir el asunto y el preencabezado (`visibleLength`). */
    public const VARIABLE_LENGTH = 10;

    /**
     * Gmail corta el correo de más de 102 KB y esconde el final, con el enlace para darse de baja (0.63.0): se avisa
     * antes, con espacio para los enlaces rastreados y los productos de cada persona. La SPA usa el mismo tope.
     */
    public const EMAIL_HEAVY_BYTES = 90_000;

    /**
     * El largo que ve quien recibe el asunto o el preencabezado: sin las etiquetas `{% … %}` y cada variable como un
     * nombre corto. Es la misma cuenta de `visibleLength` en la SPA (`features/templates/content.ts`).
     */
    public static function visibleLength(string $text): int
    {
        $visible = preg_replace('/\{%.*?%\}/s', '', $text) ?? $text;
        $visible = preg_replace('/\{\{.*?\}\}/s', str_repeat('x', self::VARIABLE_LENGTH), $visible) ?? $visible;

        return mb_strlen(trim($visible));
    }

    /** @return list<array{level: string, code: string, message: string}> */
    public static function run(Template $template, Workspace $workspace): array
    {
        $out = match ($template->channel) {
            'email' => self::email($template, $workspace),
            'sms' => self::sms($template, $workspace),
            'whatsapp' => self::whatsapp($template, $workspace),
            default => [],
        };
        $missing = self::missing($template);

        return $missing === null ? $out : [self::item('error', 'marks_pending', $missing), ...$out];
    }

    /** Lo que le falta a un mensaje que llegó de otro negocio: con «[teléfono]» o «[enlace]» sin cambiar no le sale a nadie (0.94.0). */
    public static function missing(Template $template): ?string
    {
        return PendingMarks::message([$template->subject, $template->preheader, $template->channel === 'email' ? ($template->body_html ?: $template->body_mjml) : $template->body_text, $template->wa_compose]);
    }

    /** @return list<array{level: string, code: string, message: string}> */
    private static function email(Template $template, Workspace $workspace): array
    {
        $out = [];
        $body = (string) ($template->body_html ?: $template->body_mjml);
        $subject = trim((string) $template->subject);
        if ($subject === '') {
            $out[] = self::item('error', 'subject_missing', __('Falta el asunto.'));
        } elseif (self::visibleLength($subject) > self::SUBJECT_MAX) {
            $out[] = self::item('warning', 'subject_long', __('El asunto tiene más de 80 caracteres: en el celular se corta.'));
        }
        if (self::visibleLength((string) $template->preheader) > self::PREHEADER_MAX) {
            $out[] = self::item('warning', 'preheader_long', __('El texto junto al asunto tiene más de 120 caracteres.'));
        }
        if (strlen((string) $template->body_html) > self::EMAIL_HEAVY_BYTES) {
            $out[] = self::item('warning', 'email_heavy', __('El correo pesa más de 90 KB: Gmail corta los de más de 102 KB y esconde el final, con el enlace para darse de baja. Quita bloques o imágenes pegadas en el código.'));
        }
        if (trim($body) === '') {
            $out[] = self::item('error', 'body_missing', __('El correo está vacío.'));

            return $out;
        }
        // «Escribe aquí la historia de tu marca…» es para quien escribe el correo, no para quien lo recibe (0.84.0).
        if (($sample = SampleTexts::in($subject, $template->preheader, $body)) !== null) {
            $out[] = self::item('error', 'sample_text', __('Todavía tiene un texto de ejemplo: «:text». Cámbialo por el tuyo o quita ese bloque.', ['text' => mb_strimwidth(trim($sample, '«» '), 0, 70, '…')]));
        } elseif (($figure = SampleTexts::figureIn($body)) !== null) {
            $out[] = self::item('warning', 'sample_figure', __('«:text» es una cifra de ejemplo: cámbiala por la tuya.', ['text' => $figure]));
        }
        // Las imágenes de muestra de los bloques del editor (public/images/email) son para diseñar, no para enviar.
        if (preg_match('#/images/email/placeholder-[a-z]+\.png#', $body) === 1) {
            $out[] = self::item('warning', 'placeholder_image', __('Todavía hay imágenes de muestra: cámbialas por las tuyas antes de enviar.'));
        }
        array_push($out, ...self::catalog($body, $workspace));
        if (! $template->isMarketing()) {
            return $out;
        }
        $profile = BusinessProfile::for($workspace);
        if (! self::uses($body, 'enlaces.baja')) {
            $out[] = self::item('error', 'unsubscribe_missing', __('Falta el enlace para darse de baja: agrega el bloque «Pie legal». Es obligatorio en los correos de marketing.'));
        }
        if (! self::uses($body, 'tienda.nombre') && ($profile['name'] === '' || ! str_contains($body, $profile['name']))) {
            $out[] = self::item('warning', 'sender_missing', __('Di en el pie quién envía el correo: el bloque «Pie legal» ya trae el nombre de tu negocio.'));
        }
        $hasAddress = self::uses($body, 'tienda.direccion') || self::uses($body, 'tienda.contacto')
            || ($profile['address'] !== '' && str_contains($body, $profile['address']));
        if (! $hasAddress) {
            $out[] = self::item('warning', 'address_missing', __('Pon en el pie la dirección o un contacto de tu negocio: el bloque «Pie legal» ya los trae.'));
        } elseif (! BusinessProfile::isComplete($workspace)) {
            $out[] = self::item('warning', 'profile_incomplete', __('Completa la dirección o el contacto en «Datos del negocio»: hoy el pie los mostraría vacíos.'));
        }
        if (! str_contains(mb_strtolower(strip_tags($body)), 'porque') && ! str_contains(mb_strtolower(strip_tags($body)), 'motivo')) {
            $out[] = self::item('warning', 'reason_missing', __('Explica por qué recibe el correo (por ejemplo: «Recibes este correo porque aceptaste recibir novedades»).'));
        }

        return $out;
    }

    /** @return list<array{level: string, code: string, message: string}> */
    private static function sms(Template $template, Workspace $workspace): array
    {
        $text = (string) $template->body_text;
        if (trim($text) === '') {
            return [self::item('error', 'body_missing', __('El SMS está vacío.'))];
        }
        $out = [];
        $info = SmsEstimate::forWorkspace($text, $workspace);
        if (($problem = self::smsTooLong($info, $template->sms_allow_multipart)) !== null) {
            $out[] = self::item('error', 'sms_too_long', $problem);
        }
        if ($info['encoding'] === 'UCS-2') {
            $out[] = self::item('warning', 'sms_unicode', __('«:chars» no está en el alfabeto de los SMS: el límite baja de 160 a 70 caracteres. Cámbialo (por ejemplo, «á» por «a») para que quepa más.', [
                'chars' => implode('», «', $info['offenders']),
            ]));
        }
        if ($template->isMarketing() && ! preg_match('/\b(baja|stop|salir)\b/i', $text)) {
            $out[] = self::item('error', 'sms_optout_missing', __('Los SMS de marketing deben decir cómo darse de baja (por ejemplo: «Responde BAJA para no recibir más»).'));
        }

        return $out;
    }

    /**
     * El motivo en palabras si el SMS, en el peor caso, pasa del máximo de partes (1, o 2 si la plantilla lo permite).
     *
     * @param  array{encoding: string, length: int, segments: int, single_limit: int, has_variables: bool}  $info
     */
    public static function smsTooLong(array $info, bool $allowMultipart): ?string
    {
        $max = SmsText::maxParts($allowMultipart);
        if ($info['segments'] <= $max) {
            return null;
        }
        $limit = $max === 1 ? $info['single_limit'] : $max * ($info['encoding'] === 'GSM-7' ? SmsText::GSM_PART : SmsText::UCS_PART);
        $replace = ['length' => $info['length'], 'limit' => $limit, 'n' => $info['segments'], 'over' => max(1, $info['length'] - $limit)];

        return $info['has_variables']
            ? __('Con las variables a su largo máximo el SMS llega a :length de :limit caracteres y se partiría en :n mensajes: quita :over caracteres.', $replace)
            : __('El SMS tiene :length de :limit caracteres y se partiría en :n mensajes: quita :over caracteres.', $replace);
    }

    /** @return list<array{level: string, code: string, message: string}> */
    private static function whatsapp(Template $template, Workspace $workspace): array
    {
        $wa = $template->wa_template_id !== null
            ? DB::table('wa_templates')->where('workspace_id', $workspace->id)->where('id', $template->wa_template_id)->first()
            : null;
        if ($wa === null && trim((string) $template->body_text) !== '') {
            // Escrita en el editor (0.28.0): con solo WhatsApp no oficial ya se puede usar; con el oficial falta Meta.
            if (WhatsAppApproval::textOnly($workspace->id)) {
                return [];
            }

            return [self::item('error', 'wa_not_submitted', __('Envíala a Meta: se puede usar cuando la apruebe.'))];
        }
        if ($wa === null) {
            return [self::item('error', 'wa_template_missing', __('Escribe el mensaje o elige una plantilla aprobada de WhatsApp.'))];
        }
        $out = [];
        if (strtoupper((string) $wa->status) !== 'APPROVED') {
            $out[] = self::item('error', 'wa_not_approved', __('La plantilla de WhatsApp todavía no está aprobada por Meta.'));
        }
        if ($template->isMarketing() !== (strtoupper((string) $wa->category) === 'MARKETING')) {
            $out[] = self::item('warning', 'wa_category', __('La categoría no coincide con la de Meta. No disfraces marketing de utilidad: Meta lo reclasifica y puede bloquear la plantilla.'));
        }
        $components = json_decode((string) $wa->components, true);
        $slots = WhatsAppComponents::slots(is_array($components) ? array_values($components) : []);
        $mapping = $template->variables ?? [];
        $missing = [];
        foreach (['header', 'body'] as $part) {
            foreach ($slots[$part] as $key) {
                if (! is_string($mapping[$part][$key] ?? null) || trim($mapping[$part][$key]) === '') {
                    $missing[] = $part === 'header' ? __('dato :key del encabezado', ['key' => $key]) : __('dato :key del mensaje', ['key' => $key]);
                }
            }
        }
        foreach ($slots['buttons'] as $button) {
            if ($button['needs_value'] && trim((string) ($mapping['buttons'][(string) $button['index']] ?? '')) === '') {
                $missing[] = __('botón :n', ['n' => $button['index'] + 1]);
            }
        }
        if ($slots['header_media'] !== null && trim((string) ($mapping['header_media'] ?? '')) === '') {
            $missing[] = __('archivo del encabezado');
        }
        if ($missing !== []) {
            $out[] = self::item('error', 'wa_variables_missing', __('Falta elegir qué dato va en: :list.', ['list' => implode(', ', $missing)]));
        }

        return $out;
    }

    /**
     * Las partes del texto tal cual (la vista previa ya renderizada). El cálculo vive en SmsText.
     *
     * @return array{encoding: string, length: int, segments: int}
     */
    public static function smsSegments(string $text): array
    {
        $m = SmsText::measure($text);

        return ['encoding' => $m['encoding'], 'length' => $m['length'], 'segments' => max(1, $m['segments'])];
    }

    /**
     * El carrusel de productos (0.34.0, `catalogo.*`): sin tienda conectada o con una lista vacía hoy, el correo
     * saldría sin productos. Solo avisa: la lista puede llenarse antes de enviar.
     *
     * @return list<array{level: string, code: string, message: string}>
     */
    private static function catalog(string $body, Workspace $workspace): array
    {
        if (preg_match_all('/\{%-?\s*for\s+\w+\s+in\s+catalogo\.([0-9A-Za-z_]+)/', $body, $m) === 0) {
            return [];
        }
        if (EmailCatalog::site($workspace->id) === null) {
            return [self::item('warning', 'catalog_no_store', __('El carrusel de productos necesita tu tienda conectada: sin ella, el correo sale sin productos.'))];
        }
        $empty = [];
        foreach (array_unique($m[1]) as $list) {
            if (EmailCatalog::isList($list) && EmailCatalog::products($workspace->id, $list, 1) === []) {
                $empty[] = match ($list) {
                    'novedades' => __('novedades'),
                    'en_oferta' => __('productos en oferta'),
                    default => __('una categoría'),
                };
            }
        }

        return $empty === [] ? [] : [self::item('warning', 'catalog_empty', __('El carrusel de productos (:lists) no tiene productos hoy: el correo saldría sin ellos.', ['lists' => implode(', ', array_unique($empty))]))];
    }

    /**
     * Lo que impide **enviarla** desde una campaña o una automatización (0.78.0): los errores de arriba, menos lo que se
     * resuelve solo o se revisa aparte (el enlace de baja del correo se agrega al enviar; lo de Meta, `WhatsAppApproval`).
     *
     * @return list<array{level: string, code: string, message: string}>
     */
    public static function blockers(Template $template, Workspace $workspace): array
    {
        $elsewhere = ['unsubscribe_missing', 'wa_not_submitted', 'wa_template_missing', 'wa_not_approved'];

        return array_values(array_filter(self::run($template, $workspace), fn (array $c): bool => $c['level'] === 'error' && ! in_array($c['code'], $elsewhere, true)));
    }

    /** @param list<array{level: string, code: string, message: string}> $checks */
    public static function hasErrors(array $checks): bool
    {
        return array_filter($checks, fn (array $c) => $c['level'] === 'error') !== [];
    }

    private static function uses(string $body, string $variable): bool
    {
        return (bool) preg_match('/\{\{[^}]*'.preg_quote($variable, '/').'/', $body);
    }

    /** @return array{level: string, code: string, message: string} */
    private static function item(string $level, string $code, string $message): array
    {
        return ['level' => $level, 'code' => $code, 'message' => $message];
    }
}
