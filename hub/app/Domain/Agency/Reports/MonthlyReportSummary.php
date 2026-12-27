<?php

declare(strict_types=1);

namespace App\Domain\Agency\Reports;

use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\NarrativeResult;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\Queries\ChatResults;
use App\Support\Money\NumberStyle;
use Illuminate\Support\Arr;

/**
 * El resumen del reporte mensual (M22). La IA solo redacta a partir de los
 * hechos ya calculados; `NarrativeWriter` comprueba que cada cifra exista en
 * ellos y, si no, usa la plantilla sin IA (CLAUDE.md §3.6).
 */
final class MonthlyReportSummary
{
    public const FEATURE = 'monthly_report';

    public function __construct(private readonly NarrativeWriter $writer) {}

    /**
     * @param  array<string, mixed>  $facts
     * @return array{text: string, source: string, validation: array<string, mixed>}
     */
    public function write(string $workspaceId, array $facts): array
    {
        $request = AiRequest::ask($workspaceId, self::FEATURE, self::system(),
            "Hechos del mes (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), self::schema());
        $result = $this->writer->write($request, $facts, fn (): string => self::template($facts));

        return ['text' => $this->text($result, $facts), 'source' => $result->source, 'validation' => $result->validation];
    }

    public static function system(): string
    {
        $money = NumberStyle::reportRule();

        return <<<TXT
        Escribes el resumen del reporte mensual que una agencia de marketing le entrega a su cliente (el dueño de un negocio en Latinoamérica). Español neutro, cálido y concreto; 160 palabras como máximo en total.

        Reglas:
        1. Usa solo cifras que estén en los hechos, tal como están o redondeadas. Los cambios porcentuales ya vienen calculados: no calcules cifras nuevas ni inventes ninguna.
        2. «resumen»: cuánto dinero generó la plataforma en el mes y cómo se compara con el mes anterior, en 2 o 3 frases.
        3. «destacados»: 2 o 3 frases cortas sobre lo que más aportó (módulos, KPI o hallazgos).
        4. «siguiente_paso»: una recomendación concreta para el próximo mes, respaldada por los hallazgos o las predicciones.
        5. {$money} Sin datos personales.
        6. Si los hechos traen «conversaciones», di en el resumen lo vendido por los chats (vendido: por la IA, por el equipo y en «negocios_cerrados_por_chat», que son los clientes ganados por un chat; nombra solo las partes que no están en cero) frente al mes anterior; puedes citar los chats atendidos y resueltos por la IA y el tiempo ahorrado (minutos_ahorrados u horas_ahorradas). Sin «conversaciones», no hables de chats.
        7. Si los hechos traen «retorno» con «veces», puedes decir que la plataforma generó esas veces lo que cuesta el plan (precio_plan). Sin «veces», no hables del precio del plan.
        8. Si los hechos traen «citas», di cuántas se agendaron y cuántas personas llegaron. «frase» ya compara los anuncios con su costo: puedes decirla tal cual o con otras palabras, sin cambiar sus cifras ni sus nombres. «por_venir» son citas que todavía no llegan a su fecha: nunca digas que esas personas faltaron.
        TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resumen' => ['type' => 'string'],
                'destacados' => ['type' => 'array', 'items' => ['type' => 'string']],
                'siguiente_paso' => ['type' => 'string'],
            ],
            'required' => ['resumen', 'destacados', 'siguiente_paso'],
            'additionalProperties' => false,
        ];
    }

    /** @param array<string, mixed> $facts */
    private function text(NarrativeResult $result, array $facts): string
    {
        if (! $result->fromAi()) {
            return $result->text;
        }
        $json = $result->json;
        if ($json === null) {
            return trim($result->text) !== '' ? trim($result->text) : self::template($facts);
        }
        $parts = [trim((string) ($json['resumen'] ?? ''))];
        foreach (array_slice((array) ($json['destacados'] ?? []), 0, 3) as $line) {
            if (is_string($line) && trim($line) !== '') {
                $parts[] = '• '.trim($line);
            }
        }
        if (trim((string) ($json['siguiente_paso'] ?? '')) !== '') {
            $parts[] = __('Para el próximo mes: :step', ['step' => trim((string) $json['siguiente_paso'])]);
        }
        $text = trim(implode("\n\n", array_filter($parts)));

        return $text !== '' ? $text : self::template($facts);
    }

    /** «2,8» (las veces, con un decimal si lo tiene). */
    public static function times(float $ratio): string
    {
        return NumberStyle::format($ratio, fmod($ratio, 1.0) === 0.0 ? 0 : 1);
    }

    /**
     * El resumen sin IA, con las mismas cifras.
     *
     * @param  array<string, mixed>  $facts
     */
    public static function template(array $facts): string
    {
        $currency = (string) ($facts['moneda'] ?? 'COP');
        $money = (array) ($facts['dinero_generado'] ?? []);
        $total = (float) ($money['total'] ?? 0);
        $lines = [];
        if ($total > 0) {
            $count = (int) ($money['pedidos'] ?? 0);
            $params = [
                'month' => (string) ($facts['mes'] ?? ''),
                'amount' => Money::format($total, $currency),
                'count' => Money::number($count),
                'share' => Money::percent((float) ($money['participacion_pct'] ?? 0) / 100),
            ];
            $line = ($facts['modo'] ?? 'tienda') === 'servicios'
                ? ($count === 1
                    ? __('En :month la plataforma ayudó a generar :amount con 1 negocio cerrado, el :share de las ventas del negocio.', $params)
                    : __('En :month la plataforma ayudó a generar :amount con :count negocios cerrados, el :share de las ventas del negocio.', $params))
                : ($count === 1
                    ? __('En :month la plataforma ayudó a generar :amount en 1 pedido, el :share del total de la tienda.', $params)
                    : __('En :month la plataforma ayudó a generar :amount en :count pedidos, el :share del total de la tienda.', $params));
            $change = $money['cambio_vs_anterior_pct'] ?? null;
            if (is_numeric($change)) {
                $pct = ['pct' => Money::percent(abs((float) $change) / 100)];
                // El borrador de un mes sin terminar se compara con los mismos días del mes anterior (0.76.0).
                $line .= ' '.(is_string($facts['periodo']['datos_hasta'] ?? null)
                    ? ((float) $change >= 0 ? __('Es :pct más que en los mismos días del mes anterior.', $pct) : __('Es :pct menos que en los mismos días del mes anterior.', $pct))
                    : ((float) $change >= 0 ? __('Es :pct más que el mes anterior.', $pct) : __('Es :pct menos que el mes anterior.', $pct)));
            }
            $lines[] = $line;
            $top = $money['por_modulo'][0] ?? null;
            if (is_array($top)) {
                $lines[] = '• '.__(':module fue lo que más aportó: :amount.', ['module' => $top['modulo'], 'amount' => Money::format($top['ventas'], $currency)]);
            }
        } else {
            $lines[] = __('En :month todavía no hay ventas atribuidas a la plataforma. Activar las automatizaciones de la biblioteca es el primer paso.', ['month' => (string) ($facts['mes'] ?? '')]);
        }
        $chats = $facts['conversaciones']['mes'] ?? null;
        if (is_array($chats) && (float) $chats['vendido'] > 0) {
            // La métrica que guía (0.29.0, R3): lo vendido desde los chats y quién lo cerró.
            $parts = ChatResults::parts($chats);
            $amount = ['amount' => Money::format((float) $chats['vendido'], $currency)];
            $lines[] = '• '.match (count($parts) === 1 ? $parts[0]['key'] : null) {
                'vendido_por_la_ia' => __('Por tus chats se vendieron :amount: todo lo cerró la IA.', $amount),
                'vendido_por_el_equipo' => __('Por tus chats se vendieron :amount: todo lo cerró tu equipo.', $amount),
                'negocios_cerrados_por_chat' => __('Por tus chats se vendieron :amount, en clientes ganados.', $amount),
                default => __('Por tus chats se vendieron :amount: :parts.', $amount + ['parts' => Arr::join(array_map(
                    fn (array $p): string => mb_strtolower(mb_substr($p['who'], 0, 1)).mb_substr($p['who'], 1).' '.Money::format($p['amount'], $currency), $parts), ', ', ' '.__('y').' ')]),
            };
        }
        $return = $facts['retorno'] ?? null;
        if (is_array($return) && is_numeric($return['veces'] ?? null) && is_numeric($return['precio_plan'] ?? null)) {
            // Lo que devolvió la plataforma frente a lo que cuesta (0.29.0, A5).
            $lines[] = '• '.__('La plataforma generó :ratio veces lo que cuesta el plan (:price).', [
                'ratio' => self::times((float) $return['veces']),
                'price' => Money::format((float) $return['precio_plan'], $currency),
            ]);
        }
        $visits = MonthlyReportVisits::line($facts);
        if ($visits !== null) {
            $lines[] = $visits; // las citas del mes y cuál anuncio las trae por menos (0.94.0)
        }
        $insight = $facts['hallazgos'][0] ?? null;
        if (is_array($insight)) {
            $lines[] = __('Para el próximo mes: :title.', ['title' => rtrim((string) $insight['titulo'], '.')]);
        } elseif ((int) ($facts['predicciones']['clientes_en_riesgo_alto'] ?? 0) > 0) {
            $lines[] = __('Para el próximo mes: recuperar a los :n clientes con riesgo alto de no volver.', ['n' => Money::number((int) $facts['predicciones']['clientes_en_riesgo_alto'])]);
        }

        return implode("\n\n", $lines);
    }
}
