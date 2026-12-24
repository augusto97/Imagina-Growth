<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A quien mueve la tarjeta le falta un dato que pide la etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3). La respuesta es un 422 con lo que
 * falta, ya escrito con lo que dijo el cliente (`asks`): la pantalla lo pregunta y repite el envío con `fill`, o con `anyway`.
 *
 * @phpstan-import-type Field from AskedData
 */
final class StageNeedsData extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array{key: string, label: string, kind: string}  $stage
     * @param  list<Field>  $fields
     */
    public function __construct(public readonly array $stage, public readonly array $fields)
    {
        $of = fn (callable $only): string => self::list(array_values(array_map(fn (array $f) => $f['label'], array_filter($fields, $only))));
        $empty = $of(fn (array $f) => $f['must'] && $f['value'] === null);
        $read = $of(fn (array $f) => $f['must']);
        parent::__construct((string) match (true) {
            $empty !== '' => __('Para pasar a «:stage» falta: :fields.', ['stage' => $stage['label'], 'fields' => $empty]),
            $read !== '' => __('Para pasar a «:stage», confirma: :fields.', ['stage' => $stage['label'], 'fields' => $read]),
            default => __('Antes de pasar a «:stage», completa lo que sepas: :fields.', ['stage' => $stage['label'], 'fields' => $of(fn () => true)]),
        });
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => ['asks' => [$this->getMessage()]], 'asks' => self::present($this->stage, $this->fields)], 422);
    }

    /**
     * @param  array{key: string, label: string, kind: string}  $stage
     * @param  list<Field>  $fields
     * @return array{stage: string, label: string, kind: string, fields: list<Field>}
     */
    public static function present(array $stage, array $fields): array
    {
        return ['stage' => $stage['key'], 'label' => $stage['label'], 'kind' => $stage['kind'], 'fields' => $fields];
    }

    /**
     * «Valor, Ciudad y Presupuesto».
     *
     * @param  list<string>  $labels
     */
    public static function list(array $labels): string
    {
        $last = array_pop($labels);

        return $labels === [] ? (string) $last : implode(', ', $labels).' '.__('y').' '.$last;
    }
}
