<?php

declare(strict_types=1);

namespace App\Domain\Quotes\Chat;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Quotes\Actions\RequestQuote;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Quotes\Support\QuoteEngine;
use App\Support\Money\PlusTax;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * El agente cotiza con el cotizador del negocio (0.33.0, K6; inteligencia.md §6.7).
 *
 * - `list_quote_calculators`: los cotizadores activos con sus preguntas y opciones, **sin precios**: la IA pregunta lo
 *   que falta, una o dos cosas por mensaje.
 * - `calculate_quote`: calcula el rango con `QuoteEngine` (el mismo cálculo de la página del cotizador) y, en un chat
 *   real con contacto, registra la cotización con su lead y sus eventos (`RequestQuote`, origen `quote`, valor = el punto
 *   medio). El precio sale calculado en el hub: la IA solo lo dice. Sus cifras son hechos del turno (`ReplyGuard`) y la
 *   herramienta cuenta como consulta en vivo para hablar de precio.
 *
 * Solo se ofrecen con el módulo `quotes` en el plan y al menos un cotizador activo; sin eso, el procedimiento «cotizar»
 * sigue como antes (pregunta y pasa a una persona). Repetir el cálculo con las mismas respuestas en el mismo chat en
 * 24 h no crea otra cotización. En «Pruébalo» calcula sin guardar nada.
 */
final class QuoteAgentTools
{
    public const NAMES = ['list_quote_calculators', 'calculate_quote'];

    public function __construct(private readonly Entitlements $entitlements, private readonly RequestQuote $request) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if (! $this->entitlements->allows($run->workspace, 'quotes') || ! QuoteCalculator::query()->where('status', 'active')->exists()) {
            return [];
        }

        return [$this->list(), $this->calculate($run)];
    }

    private function list(): AiTool
    {
        return new AiTool('list_quote_calculators',
            'Los cotizadores del negocio con sus preguntas y opciones (sin precios). Úsala cuando la persona pida una cotización o un presupuesto de un servicio que tenga cotizador.',
            self::schema([]),
            fn (array $in) => ['calculators' => QuoteCalculator::query()->where('status', 'active')->orderBy('name')->limit(10)->get()
                ->map(fn (QuoteCalculator $c) => self::describe($c))->values()->all(),
                'instructions' => 'Haz las preguntas que falten de forma natural, una o dos por mensaje. Con las respuestas, calcula con calculate_quote. Nunca digas un precio que no te haya dado calculate_quote.']);
    }

    private function calculate(AgentRun $run): AiTool
    {
        return new AiTool('calculate_quote',
            'Calcula el rango de precio con el cotizador del negocio y deja registrada la cotización. answers lleva una entrada por respuesta (key = la clave de la pregunta; en las de varias opciones, una entrada por opción elegida; package = la clave del paquete).',
            self::schema([
                'calculator_id' => ['type' => 'string', 'description' => 'ID del cotizador (de list_quote_calculators)'],
                'answers' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => (object) [
                    'key' => ['type' => 'string'], 'value' => ['type' => 'string'],
                ], 'required' => ['key', 'value'], 'additionalProperties' => false]],
            ]),
            function (array $in) use ($run): array {
                $calculator = $this->calculator($in['calculator_id'] ?? null);
                $answers = self::answers($calculator, (array) ($in['answers'] ?? []));
                try {
                    $estimate = QuoteEngine::estimate($calculator, $answers);
                } catch (ValidationException $e) {
                    return ['ok' => false, 'missing' => array_values(array_map(fn ($m) => (string) (is_array($m) ? ($m[0] ?? '') : $m), $e->errors())),
                        'message' => 'Faltan respuestas o alguna no es válida: pregunta eso a la persona antes de calcular.'];
                }
                $currency = (string) (($calculator->definition['currency'] ?? null) ?: ($run->workspace->currency ?: 'COP'));
                $quote = $this->record($run, $calculator, $estimate);
                $note = $calculator->definition['note'] ?? null;
                $taxed = ($calculator->definition['plus_tax'] ?? false) === true;

                return array_filter([
                    'plus_tax' => $taxed ? true : null,
                    'ok' => true,
                    'calculator' => $calculator->name,
                    'min' => self::amount($estimate['min']),
                    'max' => self::amount($estimate['max']),
                    'currency' => $currency,
                    'note' => is_string($note) && $note !== '' ? $note : null,
                    'saved' => $quote !== null,
                    'quote_id' => $quote?->publicId(),
                    'instructions' => 'Dile el rango tal cual (desde el mínimo hasta el máximo, en '.$currency.') y que es un estimado: el equipo confirma el precio final. No des otro número ni lo redondees distinto.',
                ] + PlusTax::note($taxed), fn ($v) => $v !== null);
            });
    }

    /**
     * Registra la cotización en un chat real con contacto; en «Pruébalo» o sin contacto no guarda nada. Con las mismas
     * respuestas en el mismo chat en 24 h, devuelve la que ya existe.
     *
     * @param  array{min: string, max: string, mid: string, answers: array<string, mixed>, lines: list<array{label: string, amount: string}>}  $estimate
     */
    private function record(AgentRun $run, QuoteCalculator $calculator, array $estimate): ?Quote
    {
        if ($run->isTest || $run->contact === null || $run->conversation === null) {
            return null;
        }
        $previous = Quote::query()->where('calculator_id', $calculator->id)->where('contact_id', $run->contact->id)
            ->where('created_at', '>=', now()->subDay())->orderByDesc('created_at')->get()
            ->first(fn (Quote $q) => $q->answers == $estimate['answers']);
        if ($previous !== null) {
            return $previous;
        }

        return $this->request->handle($run->workspace, $calculator, $estimate, $run->contact, $run->web(), null,
            ['channel' => $run->channel()->value, 'medium' => 'chat', 'conversation_id' => $run->conversation->publicId()]);
    }

    private function calculator(mixed $id): QuoteCalculator
    {
        $raw = is_string($id) ? (string) preg_replace('/^qc_/', '', trim($id)) : '';
        $calculator = $raw !== '' ? QuoteCalculator::query()->where('status', 'active')->find($raw) : null;
        if ($calculator === null) {
            // Con un solo cotizador activo, no hace falta que la IA acierte el ID.
            $active = QuoteCalculator::query()->where('status', 'active')->limit(2)->get();
            $calculator = $active->count() === 1 ? $active->first() : null;
        }

        return $calculator ?? throw new InvalidArgumentException('Ese cotizador no existe: usa un calculator_id de list_quote_calculators.');
    }

    /**
     * Las respuestas de la IA (`[{key, value}]`) en la forma de `QuoteEngine::estimate`: los números como número, las
     * opciones múltiples como lista y el paquete en `package`. Acepta la etiqueta de la opción en lugar de su clave.
     *
     * @param  array<int, mixed>  $pairs
     * @return array<string, mixed>
     */
    private static function answers(QuoteCalculator $calculator, array $pairs): array
    {
        $def = (array) $calculator->definition;
        $fields = collect((array) ($def['fields'] ?? []))->keyBy('key');
        $out = [];
        foreach (array_slice($pairs, 0, 40) as $pair) {
            $key = trim((string) (((array) $pair)['key'] ?? ''));
            $value = trim((string) (((array) $pair)['value'] ?? ''));
            if ($key === '' || $value === '') {
                continue;
            }
            if ($key === 'package') {
                $out['package'] = self::option((array) ($def['packages'] ?? []), $value, 'key');

                continue;
            }
            $field = $fields->get($key);
            if (! is_array($field)) {
                continue;
            }
            if ($field['type'] === 'number') {
                $out[$key] = self::number($value);
            } elseif ($field['type'] === 'checkbox') {
                $out[$key] = [...(array) ($out[$key] ?? []), self::option((array) $field['options'], $value, 'value')];
            } else {
                $out[$key] = self::option((array) $field['options'], $value, 'value');
            }
        }

        return $out;
    }

    /**
     * El primer número de lo que escribió la IA («40 m2» → 40, «1.200 metros» → 1200, «2,5» → 2.5); el texto tal cual si
     * no trae uno (el motor lo rechaza con el motivo).
     */
    private static function number(string $value): string
    {
        if (preg_match('/\d[\d.,]*/', $value, $m) !== 1) {
            return $value;
        }
        $n = rtrim($m[0], '.,');
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $n) === 1) {
            return str_replace('.', '', $n);
        }

        return str_replace(',', '.', $n);
    }

    /** @param  list<array<string, mixed>>|array<int, mixed>  $options */
    private static function option(array $options, string $value, string $id): string
    {
        foreach ($options as $o) {
            $o = (array) $o;
            if ((string) ($o[$id] ?? '') === $value || mb_strtolower((string) ($o['label'] ?? '')) === mb_strtolower($value)) {
                return (string) $o[$id];
            }
        }

        return $value;
    }

    /** @return array<string, mixed> el cotizador sin precios ni notas internas */
    private static function describe(QuoteCalculator $c): array
    {
        $def = QuoteEngine::publicDefinition($c, false);
        $fields = array_map(fn (array $f) => array_filter([
            'key' => $f['key'], 'question' => $f['label'], 'type' => $f['type'], 'required' => (bool) ($f['required'] ?? false),
            'help' => $f['help'] ?? null, 'unit' => $f['unit'] ?? null, 'min' => $f['min'] ?? null, 'max' => $f['max'] ?? null,
            'options' => isset($f['options']) ? array_map(fn (array $o) => ['value' => $o['value'], 'label' => $o['label']], (array) $f['options']) : null,
        ], fn ($v) => $v !== null), (array) $def['fields']);
        $packages = array_map(fn (array $p) => array_filter(['key' => $p['key'], 'label' => $p['label'], 'description' => $p['description'] ?? null], fn ($v) => $v !== null), (array) $def['packages']);

        return array_filter(['calculator_id' => $c->publicId(), 'name' => $c->name, 'intro' => $def['intro'] ?? null,
            'questions' => $fields, 'packages' => $packages !== [] ? $packages : null], fn ($v) => $v !== null);
    }

    /** Un monto sin ceros de más («1200000», «85000.5»): el validador de cifras lo compara con «$1.200.000». */
    private static function amount(string $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
