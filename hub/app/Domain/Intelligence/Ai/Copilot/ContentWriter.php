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

/**
 * Redactor (inteligencia.md §6.5): asuntos y preencabezados, cuerpos de plantillas
 * de WhatsApp que cumplen las reglas de Meta y variantes A/B, con el tono de marca.
 * Toda cifra debe estar en lo que dio la persona (la oferta, el precio): si el
 * modelo inventa una, se le pide corregir una vez y si insiste no se entrega.
 * Cada resultado queda en `ai_drafts` (tipo `content`) como historial.
 */
final class ContentWriter
{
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
        $result = $this->writer->write($request, $facts, fn () => '', self::validatedText(...));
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
                'No cumple las reglas del canal: '.implode(' ', $problems).' Corrígelo.'), $facts, fn () => '', self::validatedText(...));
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
