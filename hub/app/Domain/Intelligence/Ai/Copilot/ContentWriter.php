<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Copilot;

use App\Domain\Intelligence\Ai\Copilot\Models\AiDraft;
use App\Domain\Intelligence\Ai\Copilot\Support\BrandTone;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotFailed;
use App\Domain\Intelligence\Ai\Copilot\Support\WhatsAppTemplateRules;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Messaging\Support\SmsText;
use App\Domain\Templates\Support\SmsEstimate;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Redactor (inteligencia.md §6.5): asuntos y preencabezados, cuerpos de plantillas
 * de WhatsApp que cumplen las reglas de Meta, correos completos por secciones y
 * variantes A/B, con el tono de marca.
 * Toda cifra debe estar en lo que dio la persona (la oferta, el precio): si el
 * modelo inventa una, se le pide corregir una vez y si insiste no se entrega.
 * Cada resultado queda en `ai_drafts` (tipo `content`) como historial.
 */
final class ContentWriter
{
    /** Las secciones de un correo de «Crear con IA»: la SPA arma el MJML de cada una con sus propios bloques. */
    public const EMAIL_SECTIONS = ['hero', 'text', 'features', 'image_text', 'button', 'faq', 'products', 'coupon', 'book', 'whatsapp', 'signature'];

    /** De dónde salen los productos de la sección `products`. */
    public const EMAIL_PRODUCT_SOURCES = ['para_ti', 'mas_vendidos', 'novedades', 'en_oferta'];

    /** A dónde llevan los botones (nunca una URL): la tienda o el sitio, WhatsApp o agendar (solo con servicios). */
    public const EMAIL_LINKS = ['store', 'whatsapp', 'book'];

    /** Los tipos de correo del pedido, en palabras para el modelo. */
    public const EMAIL_KINDS = ['promo' => 'promoción', 'news' => 'novedades', 'welcome' => 'bienvenida', 'reminder' => 'recordatorio', 'thanks' => 'agradecimiento', 'other' => 'otro'];

    public const EMAIL_MAX_SECTIONS = 8;

    /** Los largos máximos de lo que se entrega (al modelo se le piden un poco menores). */
    public const EMAIL_MAX = ['subject' => 80, 'preheader' => 120, 'title' => 90, 'label' => 30, 'item' => 220, 'question' => 140, 'answer' => 300, 'left_out' => 300];

    /** El largo máximo del texto de cada sección. */
    public const EMAIL_TEXT_MAX = ['hero' => 300, 'text' => 900, 'image_text' => 400, 'coupon' => 300, 'book' => 300, 'whatsapp' => 220, 'signature' => 200];

    /** La única variable que puede llevar un correo de la IA, con o sin espacios. */
    private const EMAIL_NAME_TAG = '/^\{\{\s*contacto\.nombre\s*\}\}$/u';

    /** Marca de un carácter (uso privado de Unicode) que guarda el lugar de la variable mientras se limpia el texto. */
    private const NAME_MARK = "\u{E000}";

    public function __construct(
        private readonly NarrativeWriter $writer,
        private readonly BrandTone $tone,
    ) {}

    /**
     * @param  array{goal: string, offer?: string|null, audience?: string|null}  $brief
     * @return array{draft: AiDraft, variants: list<array{subject: string, preheader: string}>}
     */
    public function subjects(Workspace $workspace, ?string $userId, array $brief, int $count = 5): array
    {
        $count = max(1, min(10, $count));
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['variants'], 'properties' => [
            'variants' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['subject', 'preheader'],
                'properties' => ['subject' => ['type' => 'string'], 'preheader' => ['type' => 'string']]]],
        ]];
        $json = $this->generate($workspace, 'Escribe '.$count.' asuntos de correo (máximo 60 caracteres) con su preencabezado (máximo 90). Distintos entre sí: curiosidad, beneficio, urgencia sin mentir. Puedes usar {{ contacto.nombre }}.', $brief, $schema);
        $variants = [];
        foreach (array_slice((array) ($json['variants'] ?? []), 0, $count) as $v) {
            if (is_array($v) && trim((string) ($v['subject'] ?? '')) !== '') {
                $variants[] = ['subject' => mb_substr(trim((string) $v['subject']), 0, 120), 'preheader' => mb_substr(trim((string) ($v['preheader'] ?? '')), 0, 160)];
            }
        }

        return ['draft' => $this->store($workspace, $userId, 'subjects', $brief, ['variants' => $variants]), 'variants' => $variants];
    }

    /**
     * Cuerpo de una plantilla de WhatsApp para enviar a aprobación de Meta.
     *
     * Con `$sources` (los datos del catálogo de variables, 0.28.0, M2) cada variable dice de qué dato sale (`source`,
     * una de esas expresiones) y la respuesta trae `text`: el mismo cuerpo con las expresiones en lugar de `{{n}}`,
     * listo para el editor (null si alguna variable no tiene un dato válido). Con `fix_text` y `fix_reason` en el pedido
     * corrige un texto que Meta rechazó: los datos y las cifras del texto pasan a los hechos, así no inventa otros.
     *
     * @param  array{goal: string, offer?: string|null, audience?: string|null, fix_text?: string|null, fix_reason?: string|null}  $brief
     * @param  list<array{expr: string, label: string}>  $sources
     * @return array{draft: AiDraft, body: string, variables: list<array{index: int, meaning: string, example: string, source?: string|null}>, category: string, problems: list<string>, text?: string|null}
     */
    public function whatsapp(Workspace $workspace, ?string $userId, array $brief, string $category = 'marketing', array $sources = []): array
    {
        $category = in_array($category, ['marketing', 'utility'], true) ? $category : 'marketing';
        $exprs = array_values(array_unique(array_map(fn (array $s) => $s['expr'], $sources)));
        $item = ['index' => ['type' => 'integer'], 'meaning' => ['type' => 'string'], 'example' => ['type' => 'string']];
        $required = ['index', 'meaning', 'example'];
        if ($exprs !== []) {
            $item['source'] = ['type' => 'string', 'enum' => $exprs];
            $required[] = 'source';
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['body', 'variables'], 'properties' => [
            'body' => ['type' => 'string'],
            'variables' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => $required, 'properties' => $item]],
        ]];
        $instructions = 'Escribe el cuerpo de una plantilla de WhatsApp de categoría '.($category === 'utility' ? 'utilidad (informativa, sin promoción)' : 'marketing')
            .'. Reglas de Meta: máximo 1.024 caracteres, variables numeradas {{1}}, {{2}}… seguidas, el texto no empieza ni termina con una variable, nunca dos variables pegadas, pocas variables, sin acortadores de enlaces, sin contenido prohibido. Explica cada variable con un ejemplo.';
        if ($exprs !== []) {
            $instructions .= "\nCada variable sale de uno de estos datos (en `source`, la expresión exacta); usa solo estos:\n"
                .implode("\n", array_map(fn (array $s) => '- '.$s['expr'].' → '.$s['label'], $sources));
        }
        if (trim((string) ($brief['fix_text'] ?? '')) !== '') {
            $instructions .= "\nMeta rechazó el texto de `fix_text` por el motivo de `fix_reason`. Corrígelo para que lo apruebe: conserva la intención, los datos y las cifras del texto, y cambia solo lo necesario.";
        }
        $json = $this->generate($workspace, $instructions, $brief, $schema, fn (array $j) => WhatsAppTemplateRules::check((string) ($j['body'] ?? '')));
        $body = trim((string) ($json['body'] ?? ''));
        $variables = [];
        foreach ((array) ($json['variables'] ?? []) as $v) {
            if (is_array($v)) {
                $variable = ['index' => (int) ($v['index'] ?? 0), 'meaning' => mb_substr((string) ($v['meaning'] ?? ''), 0, 120), 'example' => mb_substr((string) ($v['example'] ?? ''), 0, 120)];
                if ($exprs !== []) {
                    $variable['source'] = in_array($v['source'] ?? null, $exprs, true) ? (string) $v['source'] : null;
                }
                $variables[] = $variable;
            }
        }
        $problems = WhatsAppTemplateRules::check($body);
        $result = ['body' => $body, 'variables' => $variables, 'category' => $category, 'problems' => $problems];
        if ($exprs !== []) {
            $result['text'] = self::liquidText($body, $variables);
        }

        return ['draft' => $this->store($workspace, $userId, 'whatsapp', $brief + ['category' => $category], $result)] + $result;
    }

    /**
     * El cuerpo con `{{n}}` y la expresión de cada variable en lugar del número; null si a alguna le falta el dato.
     *
     * @param  list<array{index: int, meaning: string, example: string, source?: string|null}>  $variables
     */
    public static function liquidText(string $body, array $variables): ?string
    {
        $by = [];
        foreach ($variables as $v) {
            $by[$v['index']] = $v['source'] ?? null;
        }
        $missing = false;
        $text = (string) preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', function (array $m) use ($by, &$missing): string {
            $source = $by[(int) $m[1]] ?? null;
            if ($source === null || $source === '') {
                $missing = true;

                return $m[0];
            }

            return $source;
        }, $body);

        return $missing ? null : $text;
    }

    /**
     * Los textos de una página de captura (M12): etiqueta, título, texto, beneficios, preguntas frecuentes y botón. Igual
     * que lo demás, sin cifras, precios ni plazos que no estén en el pedido.
     *
     * @param  array{goal: string, offer?: string|null, audience?: string|null, business?: string|null}  $brief
     * @return array{draft: AiDraft, texts: array{eyebrow: string, title: string, body: string, benefits: list<string>, faq: list<array{q: string, a: string}>, button: string}}
     */
    public function landing(Workspace $workspace, ?string $userId, array $brief): array
    {
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['eyebrow', 'title', 'body', 'benefits', 'faq', 'button'], 'properties' => [
            'eyebrow' => ['type' => 'string'], 'title' => ['type' => 'string'], 'body' => ['type' => 'string'], 'button' => ['type' => 'string'],
            'benefits' => ['type' => 'array', 'items' => ['type' => 'string']],
            'faq' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['q', 'a'],
                'properties' => ['q' => ['type' => 'string'], 'a' => ['type' => 'string']]]],
        ]];
        $instructions = 'Escribe los textos de una página de captura de datos (landing) para el negocio del pedido: una etiqueta corta sobre el título (máximo 40 caracteres), '
            .'un título que diga el beneficio (máximo 70), un texto de uno o dos párrafos (máximo 400, separados por una línea en blanco), de 3 a 5 beneficios (máximo 80 cada uno), '
            .'de 3 a 5 preguntas frecuentes con respuestas cortas (máximo 200) y el texto del botón (máximo 30) en primera persona, como «Quiero mi cotización». '
            .'La persona deja sus datos y el negocio le escribe: no prometas descuentos, precios, plazos ni garantías que no estén en el pedido.';
        $json = $this->generate($workspace, $instructions, $brief, $schema);
        $text = fn (mixed $v, int $max): string => mb_substr(trim(strip_tags(is_string($v) ? $v : '')), 0, $max);
        $faq = [];
        foreach (array_slice((array) ($json['faq'] ?? []), 0, 8) as $item) {
            if (is_array($item) && $text($item['q'] ?? '', 140) !== '') {
                $faq[] = ['q' => $text($item['q'], 140), 'a' => $text($item['a'] ?? '', 600)];
            }
        }
        $texts = [
            'eyebrow' => $text($json['eyebrow'] ?? '', 60),
            'title' => $text($json['title'] ?? '', 120),
            'body' => $text($json['body'] ?? '', 2000),
            'benefits' => array_values(array_filter(array_map(fn ($b) => $text($b, 120), array_slice((array) ($json['benefits'] ?? []), 0, 6)), fn ($b) => $b !== '')),
            'faq' => $faq,
            'button' => $text($json['button'] ?? '', 40),
        ];

        return ['draft' => $this->store($workspace, $userId, 'landing', $brief, $texts), 'texts' => $texts];
    }

    /**
     * Un correo completo por secciones («Crear con IA» del editor de correo): asunto, preencabezado y de 2 a
     * `EMAIL_MAX_SECTIONS` secciones de `EMAIL_SECTIONS`. Nunca HTML ni MJML: la SPA arma cada sección con sus bloques de
     * correo y pone el logo arriba y el pie legal abajo. Solo las secciones que le sirven a este negocio
     * (`emailSectionsFor`: productos y cupón con tienda, agendar con servicios) y, como lo demás, sin cifras, precios,
     * fechas, códigos, direcciones web, testimonios ni frases de clientes que no estén en el pedido; lo que se pidió y
     * no se pudo sin inventar lo explica `left_out`. Los botones llevan a un destino de `EMAIL_LINKS`, nunca a una URL.
     *
     * @param  array{goal: string, offer?: string|null, audience?: string|null, business?: string|null}  $brief
     * @param  array{store: bool, services: bool, category?: string|null, kind?: string|null}  $options
     * @return array{draft: AiDraft, subject: string, preheader: string, sections: list<array<string, mixed>>, left_out: string|null}
     *
     * @throws AiUnavailable
     * @throws CopilotFailed
     */
    public function email(Workspace $workspace, ?string $userId, array $brief, array $options): array
    {
        $category = ($options['category'] ?? null) === 'utility' ? 'utility' : 'marketing';
        $kind = (string) ($options['kind'] ?? '');
        $kind = array_key_exists($kind, self::EMAIL_KINDS) ? $kind : 'other';
        $store = $options['store'];
        $services = $options['services'];
        $allowed = self::emailSectionsFor($store, $services, $category, $brief['goal'].' '.($brief['offer'] ?? ''));
        $links = $services ? self::EMAIL_LINKS : array_values(array_diff(self::EMAIL_LINKS, ['book']));

        $instructions = 'Escribe un correo completo por secciones para el negocio del pedido (`business`). No escribas HTML ni MJML: solo los textos de cada sección. '
            .'El editor arma el diseño, pone el logo arriba y el pie legal abajo: no los escribas. Usa el tono de marca si viene.'
            ."\nAsunto de máximo 60 caracteres (nunca más de 80) y preencabezado de máximo 110 que complemente el asunto sin repetirlo. "
            .'Puedes usar {{ contacto.nombre }} en el asunto y en los textos; ninguna otra variable ni etiqueta.'
            ."\nDe 2 a 8 secciones cortas y fáciles de leer: una idea por sección. La primera es `hero` o `text`. Incluye un llamado a la acción claro."
            ."\nSecciones (usa solo las de `secciones_permitidas`):"
            ."\n- hero: título (máximo 70), texto corto (máximo 250) y botón."
            ."\n- text: título o null y de 1 a 3 párrafos cortos separados por una línea en blanco (máximo 800 en total)."
            ."\n- features: título o null y 2 o 3 puntos, cada uno con título y texto corto (máximo 200)."
            ."\n- image_text: título, texto (máximo 350) y botón o null; el editor pone la imagen."
            ."\n- button: solo un botón."
            ."\n- faq: título o null y de 2 a 4 preguntas con respuestas cortas (máximo 280)."
            ."\n- products: título y de dónde salen los productos (`source`): para_ti (los recomendados para cada persona), mas_vendidos, novedades o en_oferta. "
            .'El editor pone los productos con su foto y su precio: no los nombres ni escribas precios.'
            ."\n- coupon: título y texto que invita a usar el descuento del pedido. El editor pone el código: nunca lo escribas ni lo inventes."
            ."\n- book: título, texto y botón para agendar una cita."
            ."\n- whatsapp: texto que invita a escribir por WhatsApp (`text`) y el texto del botón (`label`)."
            ."\n- signature: la despedida y la firma con el nombre del negocio."
            ."\nCada botón tiene un texto de máximo 30 caracteres con un verbo o en primera persona («Quiero el mío», «Ver la tienda») y un `link` de `botones_permitidos`: "
            .'store (la tienda o el sitio), whatsapp (escribir por WhatsApp) o book (agendar). Nunca escribas direcciones web.'
            ."\nNo inventes cifras, precios, fechas, plazos, códigos de cupón, testimonios, reseñas ni frases de clientes: usa solo lo del pedido. "
            .'Si el pedido pide algo que no puedes escribir sin inventar (un testimonio, un precio que no está), déjalo por fuera y explícalo en una frase en `left_out` (máximo 250); si no dejaste nada por fuera, `left_out` es null.'
            ."\nSi `categoria` es utilidad, el correo solo informa: sin promociones, descuentos ni invitaciones a comprar.";
        $request = $brief + [
            'categoria' => $category === 'utility' ? 'utilidad' : 'marketing',
            'tipo_de_correo' => self::EMAIL_KINDS[$kind],
            'vende_productos' => $store,
            'vende_servicios' => $services,
            'secciones_permitidas' => $allowed,
            'botones_permitidos' => $links,
        ];
        $json = $this->generate($workspace, $instructions, $request, self::emailSchema($allowed, $links), fn (array $j): array => self::emailProblems($j, $allowed));

        $sections = [];
        foreach ((array) ($json['sections'] ?? []) as $raw) {
            $section = is_array($raw) ? self::emailSection($raw, $allowed, $links) : null;
            if ($section !== null) {
                $sections[] = $section;
            }
        }
        $sections = array_slice($sections, 0, self::EMAIL_MAX_SECTIONS);
        if ($sections === []) {
            throw new CopilotFailed(__('La IA no armó ninguna sección que se pueda usar. Cambia el pedido e intenta de nuevo, o arma el correo a mano.'),
                ['sections' => __('El correo no tiene secciones.')]);
        }
        $leftOut = self::emailText($json['left_out'] ?? null, self::EMAIL_MAX['left_out']);
        $email = [
            'subject' => self::emailText($json['subject'] ?? null, self::EMAIL_MAX['subject']),
            'preheader' => self::emailText($json['preheader'] ?? null, self::EMAIL_MAX['preheader']),
            'sections' => $sections,
            'left_out' => $leftOut !== '' ? $leftOut : null,
        ];
        $input = $brief + ['category' => $category, 'kind' => $kind, 'store' => $store, 'services' => $services];

        return ['draft' => $this->store($workspace, $userId, 'email', $input, $email)] + $email;
    }

    /**
     * Las secciones que puede usar un correo: los productos solo con tienda y en un correo de marketing; el cupón además
     * solo si el pedido habla de un descuento, un cupón o el envío gratis; agendar solo con servicios.
     *
     * @return list<string>
     */
    public static function emailSectionsFor(bool $store, bool $services, string $category, string $ask): array
    {
        $marketing = $category !== 'utility';

        return array_values(array_filter(self::EMAIL_SECTIONS, fn (string $type): bool => match ($type) {
            'products' => $store && $marketing,
            'coupon' => $store && $marketing && self::mentionsDiscount($ask),
            'book' => $services,
            default => true,
        }));
    }

    /** ¿El pedido habla de un descuento, un cupón o el envío gratis? Sin tildes ni mayúsculas. */
    public static function mentionsDiscount(string $text): bool
    {
        $text = Str::lower(Str::ascii($text));

        return preg_match('/\b(descuentos?|dctos?|cupon(es)?|rebajas?)\b|\b(envios?|domicilios?) (gratis|gratuitos?|sin costo)\b|\d\s*%/', $text) === 1;
    }

    /**
     * El esquema de la respuesta: cada sección es una de las formas permitidas (`anyOf`, con `type` fijo), todo
     * obligatorio y lo opcional en null.
     *
     * @param  list<string>  $allowed
     * @param  list<string>  $links
     * @return array<string, mixed>
     */
    private static function emailSchema(array $allowed, array $links): array
    {
        $string = ['type' => 'string'];
        $nullable = ['type' => ['string', 'null']];
        $button = ['type' => 'object', 'additionalProperties' => false, 'required' => ['label', 'link'],
            'properties' => ['label' => $string, 'link' => ['type' => 'string', 'enum' => $links]]];
        $list = fn (array $props): array => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
            'required' => array_keys($props), 'properties' => $props]];
        $fields = [
            'hero' => ['title' => $string, 'text' => $string, 'button' => $button],
            'text' => ['title' => $nullable, 'text' => $string],
            'features' => ['title' => $nullable, 'items' => $list(['title' => $string, 'text' => $string])],
            'image_text' => ['title' => $string, 'text' => $string, 'button' => ['anyOf' => [$button, ['type' => 'null']]]],
            'button' => ['button' => $button],
            'faq' => ['title' => $nullable, 'items' => $list(['q' => $string, 'a' => $string])],
            'products' => ['title' => $string, 'source' => ['type' => 'string', 'enum' => self::EMAIL_PRODUCT_SOURCES]],
            'coupon' => ['title' => $string, 'text' => $string],
            'book' => ['title' => $string, 'text' => $string, 'button' => $button],
            'whatsapp' => ['text' => $string, 'label' => $string],
            'signature' => ['text' => $string],
        ];
        $shapes = [];
        foreach ($allowed as $type) {
            $props = ['type' => ['type' => 'string', 'enum' => [$type]]] + ($fields[$type] ?? []);
            $shapes[] = ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($props), 'properties' => $props];
        }

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['subject', 'preheader', 'sections', 'left_out'], 'properties' => [
            'subject' => $string, 'preheader' => $string,
            'sections' => ['type' => 'array', 'items' => ['anyOf' => $shapes]],
            'left_out' => $nullable,
        ]];
    }

    /**
     * Lo que no cumple la forma del correo, en palabras para el modelo (una corrección en `generate()`).
     *
     * @param  array<string, mixed>  $json
     * @param  list<string>  $allowed
     * @return list<string>
     */
    public static function emailProblems(array $json, array $allowed): array
    {
        $problems = [];
        $sections = array_values(array_filter((array) ($json['sections'] ?? []), 'is_array'));
        $types = array_map(fn (array $s): string => is_string($s['type'] ?? null) ? $s['type'] : '', $sections);
        if (count($sections) < 2 || count($sections) > self::EMAIL_MAX_SECTIONS) {
            $problems[] = 'Usa de 2 a '.self::EMAIL_MAX_SECTIONS.' secciones (hay '.count($sections).').';
        }
        if ($types !== [] && ! in_array($types[0], ['hero', 'text'], true)) {
            $problems[] = 'La primera sección debe ser «hero» o «text».';
        }
        if (array_diff($types, $allowed) !== []) {
            $problems[] = 'Usa solo las secciones permitidas: '.implode(', ', $allowed).'.';
        }
        $subject = is_string($json['subject'] ?? null) ? trim($json['subject']) : '';
        if ($subject === '' || mb_strlen($subject) > self::EMAIL_MAX['subject']) {
            $problems[] = 'El asunto debe tener entre 1 y 60 caracteres (tiene '.mb_strlen($subject).').';
        }
        $preheader = is_string($json['preheader'] ?? null) ? trim($json['preheader']) : '';
        if (mb_strlen($preheader) > self::EMAIL_MAX['preheader']) {
            $problems[] = 'El preencabezado debe tener máximo 110 caracteres (tiene '.mb_strlen($preheader).').';
        }
        foreach ($sections as $s) {
            $items = count((array) ($s['items'] ?? []));
            if (($s['type'] ?? null) === 'features' && ($items < 2 || $items > 3)) {
                $problems[] = 'La sección «features» lleva 2 o 3 puntos.';
            } elseif (($s['type'] ?? null) === 'faq' && ($items < 2 || $items > 4)) {
                $problems[] = 'La sección «faq» lleva de 2 a 4 preguntas.';
            }
        }
        $action = array_filter($sections, fn (array $s): bool => in_array($s['type'] ?? null, ['hero', 'button', 'book', 'whatsapp', 'products', 'coupon'], true)
            || (($s['type'] ?? null) === 'image_text' && is_array($s['button'] ?? null)));
        if ($sections !== [] && $action === []) {
            $problems[] = 'Falta un llamado a la acción claro: un botón, agendar o escribir por WhatsApp.';
        }
        $strings = [];
        array_walk_recursive($json, function (mixed $v) use (&$strings): void {
            if (is_string($v)) {
                $strings[] = $v;
            }
        });
        $all = implode("\n", $strings);
        if (preg_match('~(?:https?://|\bwww\.)\S~i', $all) === 1) {
            $problems[] = 'Quita las direcciones web: los botones ya llevan a la tienda, a WhatsApp o a agendar.';
        }
        $otherTags = array_filter(self::liquidTags($all), fn (string $tag): bool => preg_match(self::EMAIL_NAME_TAG, $tag) !== 1);
        if (str_contains($all, '{%') || $otherTags !== []) {
            $problems[] = 'La única variable que puedes usar es {{ contacto.nombre }}.';
        }

        return $problems;
    }

    /**
     * Una sección limpia, o null si no es de un tipo permitido o queda vacía.
     *
     * @param  array<mixed>  $raw
     * @param  list<string>  $allowed
     * @param  list<string>  $links
     * @return array<string, mixed>|null
     */
    private static function emailSection(array $raw, array $allowed, array $links): ?array
    {
        $type = is_string($raw['type'] ?? null) ? $raw['type'] : '';
        if (! in_array($type, $allowed, true)) {
            return null;
        }
        $title = self::emailText($raw['title'] ?? null, self::EMAIL_MAX['title']);
        $text = self::emailText($raw['text'] ?? null, self::EMAIL_TEXT_MAX[$type] ?? self::EMAIL_MAX['item'], in_array($type, ['text', 'signature'], true));
        $button = self::emailButton($raw['button'] ?? null, $links);
        $items = function (string $a, int $maxA, string $b, int $maxB, int $limit) use ($raw): array {
            $out = [];
            foreach ((array) ($raw['items'] ?? []) as $item) {
                $one = is_array($item) ? [$a => self::emailText($item[$a] ?? null, $maxA), $b => self::emailText($item[$b] ?? null, $maxB)] : null;
                // Un punto necesita su texto; una pregunta, la pregunta y la respuesta.
                if ($one !== null && $one[$b] !== '' && ($a === 'title' || $one[$a] !== '')) {
                    $out[] = $one;
                }
            }

            return array_slice($out, 0, $limit);
        };

        $section = match ($type) {
            'hero', 'image_text', 'book' => $title === '' && $text === '' ? null : ['type' => $type, 'title' => $title, 'text' => $text, 'button' => $button],
            'text' => $text === '' ? null : ['type' => $type, 'title' => $title !== '' ? $title : null, 'text' => $text],
            'features' => ['type' => $type, 'title' => $title !== '' ? $title : null, 'items' => $items('title', self::EMAIL_MAX['title'], 'text', self::EMAIL_MAX['item'], 3)],
            'faq' => ['type' => $type, 'title' => $title !== '' ? $title : null, 'items' => $items('q', self::EMAIL_MAX['question'], 'a', self::EMAIL_MAX['answer'], 4)],
            'button' => $button === null ? null : ['type' => $type, 'button' => $button],
            'products' => ['type' => $type, 'title' => $title,
                'source' => in_array($raw['source'] ?? null, self::EMAIL_PRODUCT_SOURCES, true) ? (string) $raw['source'] : 'mas_vendidos'],
            'coupon' => $title === '' && $text === '' ? null : ['type' => $type, 'title' => $title, 'text' => $text],
            'whatsapp' => $text === '' ? null : ['type' => $type, 'text' => $text,
                'label' => self::emailText($raw['label'] ?? null, self::EMAIL_MAX['label']) ?: __('Escribir por WhatsApp')],
            'signature' => $text === '' ? null : ['type' => $type, 'text' => $text],
            default => null,
        };

        return $section !== null && array_key_exists('items', $section) && $section['items'] === [] ? null : $section;
    }

    /**
     * Un botón con texto y un destino permitido (si el destino no lo es, la tienda o el sitio); null sin texto.
     *
     * @param  list<string>  $links
     * @return array{label: string, link: string}|null
     */
    private static function emailButton(mixed $raw, array $links): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $label = self::emailText($raw['label'] ?? null, self::EMAIL_MAX['label']);
        $link = is_string($raw['link'] ?? null) && in_array($raw['link'], $links, true) ? $raw['link'] : 'store';

        return $label === '' ? null : ['label' => $label, 'link' => $link];
    }

    /**
     * Un texto del correo limpio: sin HTML, sin Liquid salvo `{{ contacto.nombre }}` (con sus espacios), sin
     * direcciones web, con los espacios en orden y su largo máximo. Con `$paragraphs`, hasta 3 párrafos separados por
     * una línea en blanco.
     */
    private static function emailText(mixed $value, int $max, bool $paragraphs = false): string
    {
        if (! is_string($value)) {
            return '';
        }
        $text = strip_tags(str_replace(["\r\n", "\r"], "\n", $value));
        $text = (string) preg_replace('/\{%.*?%\}/su', ' ', $text);
        // La variable del nombre pasa por una marca de un carácter mientras se limpia lo demás.
        $text = (string) preg_replace_callback('/\{\{.*?\}\}/su', fn (array $m): string => preg_match(self::EMAIL_NAME_TAG, $m[0]) === 1 ? self::NAME_MARK : ' ', $text);
        $text = str_replace(['{{', '}}', '{%', '%}'], ' ', $text);
        $text = (string) preg_replace('~(?:https?://|\bwww\.)\S+~iu', ' ', $text);
        $clean = fn (string $t): string => trim((string) preg_replace(['/[^\S\n]+/u', '/ *\n */u', '/ +([,.;:!?)»])/u'], [' ', "\n", '$1'], $t));
        if ($paragraphs) {
            $parts = array_filter(array_map(fn (string $p): string => $clean((string) preg_replace('/\s+/u', ' ', $p)), preg_split('/\n\s*\n/u', $text) ?: []), fn (string $p): bool => $p !== '');
            $text = implode("\n\n", array_slice($parts, 0, 3));
        } else {
            $text = $clean((string) preg_replace('/\s+/u', ' ', $text));
        }
        $text = str_replace(self::NAME_MARK, '{{ contacto.nombre }}', $text);
        // Si el tope corta la variable por la mitad, se quita el pedazo.
        $text = (string) preg_replace('/\{\{[^}]*\}?$/u', '', mb_substr($text, 0, $max));

        return rtrim($text);
    }

    /**
     * Las etiquetas `{{ … }}` de un texto.
     *
     * @return list<string>
     */
    private static function liquidTags(string $text): array
    {
        preg_match_all('/\{\{.*?\}\}/su', $text, $m);

        return $m[0];
    }

    /**
     * Variantes A/B de un texto (asunto, cuerpo o WhatsApp).
     *
     * @return array{draft: AiDraft, variants: list<string>}
     */
    public function variants(Workspace $workspace, ?string $userId, string $text, string $kind = 'subject', int $count = 3): array
    {
        $count = max(1, min(5, $count));
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['variants'], 'properties' => [
            'variants' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]];
        $what = match ($kind) {
            'whatsapp' => 'del cuerpo de WhatsApp (conserva las variables {{n}} y las reglas de Meta)',
            'sms' => 'del SMS. Cada variante debe caber en UN solo SMS: máximo '.SmsText::GSM_SINGLE.' caracteres contando cada variable {{ … }} con su largo máximo '
                .'(un nombre ocupa 20 y un enlace '.SmsEstimate::limits($workspace)['link_length'].'), solo con letras del alfabeto de los SMS: sin á, í, ó, ú (escribe a, i, o, u; la é y la ñ sí van), '
                .'sin emojis ni comillas tipográficas. Conserva las variables {{ … }} tal cual y la frase para darse de baja si el texto la tiene',
            'body' => 'del texto del correo',
            default => 'del asunto (máximo 60 caracteres)',
        };
        $rules = match ($kind) {
            'whatsapp' => fn (array $j) => array_merge(...array_map(fn ($v) => WhatsAppTemplateRules::check((string) $v), (array) ($j['variants'] ?? [])) ?: [[]]),
            'sms' => fn (array $j) => self::smsProblems($workspace, (array) ($j['variants'] ?? [])),
            default => null,
        };
        $json = $this->generate($workspace, "Escribe {$count} variantes {$what} para una prueba A/B. Cambia el enfoque, no solo palabras.", ['goal' => $text], $schema, $rules);
        $variants = array_values(array_filter(array_map(fn ($v) => trim(mb_substr((string) $v, 0, $kind === 'subject' ? 120 : 1024)), array_slice((array) ($json['variants'] ?? []), 0, $count))));
        if ($kind === 'sms') {
            // Lo que aun corregido no cabe en un mensaje no se entrega.
            $variants = array_values(array_filter($variants, fn (string $v): bool => self::smsProblems($workspace, [$v]) === []));
        }

        return ['draft' => $this->store($workspace, $userId, 'variants', ['text' => $text, 'kind' => $kind], ['variants' => $variants]), 'variants' => $variants];
    }

    /**
     * Las variantes de SMS que en el peor caso (SmsEstimate) no caben en un mensaje, en palabras para el modelo.
     *
     * @param  array<int|string, mixed>  $variants
     * @return list<string>
     */
    public static function smsProblems(Workspace $workspace, array $variants): array
    {
        $problems = [];
        foreach (array_values($variants) as $i => $variant) {
            $info = SmsEstimate::forWorkspace(trim((string) $variant), $workspace);
            if ($info['segments'] > 1) {
                $problems[] = 'La variante '.($i + 1).' ocupa '.$info['length'].' de '.$info['single_limit'].' caracteres'
                    .($info['offenders'] !== [] ? ' porque usa «'.implode('», «', $info['offenders']).'», que no van en un SMS' : '').'.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $schema
     * @param  (callable(array<string, mixed>): list<string>)|null  $rules  reglas extra (WhatsApp)
     * @return array<string, mixed>
     *
     * @throws AiUnavailable
     * @throws CopilotFailed
     */
    private function generate(Workspace $workspace, string $instructions, array $brief, array $schema, ?callable $rules = null): array
    {
        $tone = $this->tone->cached($workspace);
        $system = "Eres el redactor de Imagina Growth para tiendas de Colombia, México y Venezuela. Español neutro, claro y cercano. No inventes cifras, precios, fechas ni códigos de cupón: usa solo los del pedido. No uses datos personales.\n".$instructions;
        $prompt = (string) json_encode(['pedido' => array_filter($brief, fn ($v) => $v !== null && $v !== ''), 'tono_de_marca' => $tone !== null ? array_intersect_key($tone, array_flip(['summary', 'traits', 'do', 'dont'])) : null], JSON_UNESCAPED_UNICODE);
        $request = AiRequest::ask($workspace->id, 'content', $system, $prompt, $schema);
        $facts = ['pedido' => $brief];
        $result = $this->writer->write($request, $facts, fn () => '', self::validatedText(...), exact: true);
        if (! $result->fromAi() || $result->json === null) {
            $reason = (string) ($result->validation['fallback_reason'] ?? 'numbers');
            if ($reason !== 'numbers') {
                throw new AiUnavailable($reason, __('La IA no está disponible ahora. Escribe el texto a mano.'));
            }
            throw new CopilotFailed(__('La IA propuso cifras que no están en tu pedido dos veces. Revisa el pedido o escribe el texto a mano.'));
        }
        if ($rules !== null && ($problems = $rules($result->json)) !== []) {
            // Una corrección por las reglas del canal (las de Meta, el largo del SMS), validando otra vez las cifras.
            $retry = $this->writer->write($request->followUp((string) json_encode($result->json, JSON_UNESCAPED_UNICODE),
                'No cumple las reglas del canal: '.implode(' ', $problems).' Corrígelo.'), $facts, fn () => '', self::validatedText(...), exact: true);
            if ($retry->fromAi() && $retry->json !== null) {
                return $retry->json;
            }
        }

        return $result->json;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $output
     */
    private function store(Workspace $workspace, ?string $userId, string $type, array $input, array $output): AiDraft
    {
        return AiDraft::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $userId, 'kind' => 'content',
            'prompt' => mb_substr((string) ($input['goal'] ?? $input['text'] ?? ''), 0, 2000),
            'proposal' => ['type' => $type, 'input' => $input, 'output' => $output], 'model' => AiModels::resolve('content')['model'],
        ]);
    }

    /** Los textos de la respuesta sin las variables (`{{1}}`, `{{ contacto.nombre }}`), que no son cifras. */
    public static function validatedText(AiResult $result): string
    {
        $out = [];
        $json = $result->json ?? [];
        array_walk_recursive($json, function (mixed $v, int|string $key) use (&$out): void {
            if (is_string($v) && $key !== 'example') {
                $out[] = $v;
            }
        });

        return (string) preg_replace('/\{\{[^}]*\}\}/', ' ', $result->json !== null ? implode("\n", $out) : $result->text);
    }
}
