<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Forms\Support\FlowJson;
use Illuminate\Validation\ValidationException;

/**
 * Del formulario del editor a los `components` de la Graph API (M08 para
 * WhatsApp): encabezado, cuerpo con variables {{1}}…{{n}} y sus ejemplos, pie y
 * botones. Un botón URL «con seguimiento» apunta a `{links_url}/c/{{1}}`: al
 * enviar, el parámetro es el código del enlace rastreado (LinkRewriter).
 *
 * Llamadas de WhatsApp (0.36.0, docs/diseno/llamadas-whatsapp.md): el botón «Llamar por WhatsApp» (`voice_call`, con
 * `ttl_minutes` opcional: cuánto sirve el botón; Meta usa 7 días si no se dice) y el componente
 * `call_permission_request` («¿Te podemos llamar?»: cuerpo obligatorio, encabezado y pie opcionales, sin otros botones,
 * solo de marketing o de utilidad). Quién los puede usar lo decide WaTemplateController (número con las llamadas activas).
 */
final class WaTemplateBuilder
{
    /** Palabras que delatan marketing en una plantilla de utilidad (cumplimiento.md §5.1). */
    /** Largo del texto del botón «Llamar por WhatsApp» [verificar con Meta]. */
    public const VOICE_CALL_TEXT_MAX = 20;

    /** Días que sirve el botón «Llamar por WhatsApp» (`ttl_minutes` de 1.440 a 43.200 minutos) [verificar con Meta]. */
    public const VOICE_CALL_DAYS = [1, 30];

    /** Componente de Meta para pedir el permiso de llamar en una plantilla. */
    public const CALL_PERMISSION = 'call_permission_request';

    public const MARKETING_WORDS = ['descuento', 'oferta', 'promo', 'promoción', 'cupón', 'cupon', 'gratis', 'rebaja', 'aprovecha', 'compra ya', 'compra ahora', 'black friday', 'liquidación', '%', 'últimas unidades', '2x1', 'novedades', 'lanzamiento'];

    /**
     * @param  array<string, mixed>  $data  header, body, footer, buttons
     * @return list<array<string, mixed>>
     */
    public static function components(array $data): array
    {
        $components = [];
        $header = (array) ($data['header'] ?? []);
        $format = strtoupper((string) ($header['format'] ?? 'NONE'));
        if ($format === 'TEXT' && trim((string) ($header['text'] ?? '')) !== '') {
            $text = trim((string) $header['text']);
            $component = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $text];
            if (self::variables($text) !== []) {
                $component['example'] = ['header_text' => [(string) ($header['example'] ?? 'Ana')]];
            }
            $components[] = $component;
        } elseif (in_array($format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            // Aquí queda la URL del ejemplo (vista previa y edición); al enviar a Meta, MetaHeaderSample la sube con la
            // carga reanudable y manda el identificador que devuelve (`h`), que es lo que Meta revisa.
            $sample = trim((string) ($header['example'] ?? ''));
            if (! MetaHeaderSample::isUrl($sample)) {
                throw ValidationException::withMessages(['header.example' => __('Pega la dirección (https) de un archivo de ejemplo para el encabezado: Meta lo pide para revisar la plantilla.')]);
            }
            $components[] = ['type' => 'HEADER', 'format' => $format, 'example' => ['header_handle' => [$sample]]];
        }

        $body = trim((string) ($data['body']['text'] ?? ''));
        $vars = self::variables($body);
        $examples = array_values(array_map('strval', (array) ($data['body']['examples'] ?? [])));
        if ($vars !== [] && $vars !== range(1, count($vars))) {
            throw ValidationException::withMessages(['body.text' => __('Las variables deben ir en orden: {{1}}, {{2}}, {{3}}…')]);
        }
        if (count($examples) < count($vars) || in_array('', array_slice($examples, 0, count($vars)), true)) {
            throw ValidationException::withMessages(['body.examples' => __('Escribe un ejemplo para cada variable: Meta lo pide para revisar la plantilla.')]);
        }
        $component = ['type' => 'BODY', 'text' => $body];
        if ($vars !== []) {
            $component['example'] = ['body_text' => [array_slice($examples, 0, count($vars))]];
        }
        $components[] = $component;

        if (trim((string) ($data['footer']['text'] ?? '')) !== '') {
            $components[] = ['type' => 'FOOTER', 'text' => trim((string) $data['footer']['text'])];
        }

        $permission = ! empty($data['call_permission']);
        self::checkCalling(array_values((array) ($data['buttons'] ?? [])), $permission, (string) ($data['category'] ?? ''));
        if ($permission) {
            $components[] = ['type' => self::CALL_PERMISSION];
        }

        $buttons = [];
        $voiceCalls = 0;
        foreach ((array) ($data['buttons'] ?? []) as $button) {
            $type = strtoupper((string) ($button['type'] ?? ''));
            $text = trim((string) ($button['text'] ?? ''));
            if ($type === 'VOICE_CALL') {
                $buttons[] = self::voiceCall($text, $button['ttl_days'] ?? null, ++$voiceCalls);

                continue;
            }
            $buttons[] = match ($type) {
                'URL' => ! empty($button['tracked'])
                    ? ['type' => 'URL', 'text' => $text, 'url' => ContactLinkToken::base().'/c/{{1}}', 'example' => [ContactLinkToken::base().'/c/Ab3dEf7h']]
                    : ['type' => 'URL', 'text' => $text, 'url' => (string) ($button['url'] ?? '')],
                'QUICK_REPLY' => ['type' => 'QUICK_REPLY', 'text' => $text],
                'PHONE_NUMBER' => ['type' => 'PHONE_NUMBER', 'text' => $text, 'phone_number' => (string) ($button['phone'] ?? '')],
                // «Abrir un formulario» (0.81.0): `TemplateForms` ya lo publicó y puso su `flow_id`.
                'FLOW' => ['type' => 'FLOW', 'text' => $text, 'flow_id' => (string) ($button['flow_id'] ?? ''), 'flow_action' => 'navigate', 'navigate_screen' => FlowJson::SCREEN],
                'COPY_CODE' => ['type' => 'COPY_CODE', 'example' => (string) ($button['example'] ?? 'CUPON10')],
                default => throw ValidationException::withMessages(['buttons' => __('Tipo de botón no válido.')]),
            };
        }
        if ($buttons !== []) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return $components;
    }

    /**
     * ¿La plantilla trae algo de las llamadas de WhatsApp (el botón o el permiso)? Solo un número con las llamadas
     * activas las puede crear.
     *
     * @param  list<array<string, mixed>>  $components
     */
    public static function usesCalling(array $components): bool
    {
        foreach ($components as $component) {
            $type = strtolower((string) ($component['type'] ?? ''));
            if ($type === self::CALL_PERMISSION) {
                return true;
            }
            if ($type === 'buttons') {
                foreach ((array) ($component['buttons'] ?? []) as $button) {
                    if (is_array($button) && strtolower((string) ($button['type'] ?? '')) === 'voice_call') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * **Las** reglas de las llamadas en una plantilla (0.36.0): el permiso para llamar va sin otros botones y solo en una de
     * marketing o de utilidad; un solo botón «Llamar por WhatsApp», con su texto de 1 a 20 letras y de 1 a 30 días. Las
     * usan `components()` (Las de Meta, la biblioteca) y el editor de una sola pantalla al guardar (TemplateController).
     * Quién las puede usar (un número con las llamadas activas) lo decide `CallingAccount::guardTemplate`.
     *
     * @param  list<mixed>  $buttons
     */
    public static function checkCalling(array $buttons, bool $permission, string $category): void
    {
        if ($permission) {
            if (! in_array(strtoupper($category), ['MARKETING', 'UTILITY'], true)) {
                throw ValidationException::withMessages(['call_permission' => __('El permiso para llamar va en una plantilla de marketing o de utilidad.')]);
            }
            if ($buttons !== []) {
                throw ValidationException::withMessages(['buttons' => __('Una plantilla que pide permiso para llamar no lleva otros botones: Meta pone el suyo.')]);
            }
        }
        $voiceCalls = 0;
        foreach ($buttons as $button) {
            $button = (array) $button;
            if (strtoupper((string) ($button['type'] ?? '')) === 'VOICE_CALL') {
                self::voiceCall(trim((string) ($button['text'] ?? '')), $button['ttl_days'] ?? null, ++$voiceCalls);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function voiceCall(string $text, mixed $days, int $count): array
    {
        if ($count > 1) {
            throw ValidationException::withMessages(['buttons' => __('Solo un botón de «Llamar por WhatsApp» por plantilla.')]);
        }
        if ($text === '' || mb_strlen($text) > self::VOICE_CALL_TEXT_MAX) {
            throw ValidationException::withMessages(['buttons' => __('El texto del botón de llamar va de 1 a :max letras.', ['max' => self::VOICE_CALL_TEXT_MAX])]);
        }
        $button = ['type' => 'voice_call', 'text' => $text];
        if ($days !== null && $days !== '') {
            $days = (int) $days;
            [$min, $max] = self::VOICE_CALL_DAYS;
            if ($days < $min || $days > $max) {
                throw ValidationException::withMessages(['buttons' => __('El botón de llamar sirve de :min a :max días.', ['min' => $min, 'max' => $max])]);
            }
            $button['ttl_minutes'] = $days * 1440;
        }

        return $button;
    }

    /** @return list<int> números de las variables {{n}} en orden de aparición, sin repetir */
    public static function variables(string $text): array
    {
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $text, $m);
        $vars = array_values(array_unique(array_map('intval', $m[1])));
        sort($vars);

        return $vars;
    }

    /**
     * Palabras de marketing en una plantilla que no es de marketing.
     *
     * @param  list<array<string, mixed>>  $components
     * @return list<string>
     */
    public static function marketingWords(string $category, array $components): array
    {
        if ($category === 'MARKETING') {
            return [];
        }
        $text = '';
        foreach ($components as $c) {
            $text .= ' '.mb_strtolower((string) ($c['text'] ?? ''));
        }

        return array_values(array_filter(self::MARKETING_WORDS, fn (string $w) => str_contains($text, $w)));
    }
}
