<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\AskData;

use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Las preguntas rápidas de «Pregúntale a tus datos» (0.61.0): preguntas útiles ya armadas como consulta del catálogo,
 * que se responden sin IA (la cifra, la tabla y el gráfico salen de los datos y la frase es la plantilla de
 * `AskYourData::templateFor`). Sirven con la IA apagada, fuera del plan o sin cupo, y no gastan IA. Cada negocio ve las
 * suyas: una tienda pregunta por ventas, canales, ciudades, pagos y chats; un negocio de servicios, por contactos, citas,
 * chats y visitas de la web; con los dos, todas.
 */
final class QuickQuestions
{
    /**
     * `range`: `month` (del día 1 a hoy) o los últimos N días (`days`).
     *
     * @var array<string, array{audience: 'store'|'services', metrics: list<string>, dimensions: list<string>, range: 'month'|'days', days?: int, compare: string, limit?: int}>
     */
    public const ALL = [
        'sales_30d' => ['audience' => 'store', 'metrics' => ['revenue', 'orders', 'aov'], 'dimensions' => ['date'], 'range' => 'days', 'days' => 30, 'compare' => 'previous'],
        'sales_by_channel' => ['audience' => 'store', 'metrics' => ['revenue', 'orders'], 'dimensions' => ['channel'], 'range' => 'month', 'compare' => 'none', 'limit' => 12],
        'chat_sales' => ['audience' => 'store', 'metrics' => ['chat_sales', 'chat_orders', 'chats'], 'dimensions' => ['date'], 'range' => 'month', 'compare' => 'previous'],
        'sales_by_city' => ['audience' => 'store', 'metrics' => ['revenue', 'orders'], 'dimensions' => ['city'], 'range' => 'days', 'days' => 90, 'compare' => 'none', 'limit' => 10],
        'payment_methods' => ['audience' => 'store', 'metrics' => ['orders', 'revenue'], 'dimensions' => ['payment_method'], 'range' => 'days', 'days' => 90, 'compare' => 'none', 'limit' => 10],
        'leads_30d' => ['audience' => 'services', 'metrics' => ['leads_new', 'leads_won', 'leads_won_value'], 'dimensions' => ['date'], 'range' => 'days', 'days' => 30, 'compare' => 'previous'],
        'appointments_30d' => ['audience' => 'services', 'metrics' => ['appointments_booked', 'appointments_completed', 'appointments_no_show'], 'dimensions' => ['date'], 'range' => 'days', 'days' => 30, 'compare' => 'previous'],
        'chats_month' => ['audience' => 'services', 'metrics' => ['chats', 'chat_sales'], 'dimensions' => ['date'], 'range' => 'month', 'compare' => 'previous'],
        'visits_by_channel' => ['audience' => 'services', 'metrics' => ['sessions', 'users'], 'dimensions' => ['channel'], 'range' => 'days', 'days' => 30, 'compare' => 'none', 'limit' => 12],
    ];

    /**
     * Las preguntas del negocio, en orden, con su texto.
     *
     * @return list<array{key: string, question: string}>
     */
    public static function for(Workspace $workspace): array
    {
        $type = StrategyContext::for($workspace)->businessType();
        $out = [];
        foreach (self::ALL as $key => $spec) {
            if ($type === 'both' || $spec['audience'] === $type) {
                $out[] = ['key' => $key, 'question' => self::question($key)];
            }
        }

        return $out;
    }

    /** La pregunta en palabras (lang/es/ai.php → `quick.<clave>`). */
    public static function question(string $key): string
    {
        return (string) __('ai.quick.'.$key);
    }

    /**
     * La entrada de `MetricQueryTool` para una pregunta, con las fechas de hoy en la zona del negocio; null si la clave
     * no existe o no es de este negocio.
     *
     * @return array<string, mixed>|null
     */
    public static function input(Workspace $workspace, string $key): ?array
    {
        $keys = array_column(self::for($workspace), 'key');
        if (! in_array($key, $keys, true)) {
            return null;
        }
        $spec = self::ALL[$key];
        $today = CarbonImmutable::now((string) ($workspace->timezone ?: 'UTC'))->startOfDay();
        $from = $spec['range'] === 'month' ? $today->startOfMonth() : $today->subDays(($spec['days'] ?? 30) - 1);

        return [
            'metrics' => $spec['metrics'],
            'dimensions' => $spec['dimensions'],
            'from' => $from->toDateString(),
            'to' => $today->toDateString(),
            'compare' => $spec['compare'],
            'granularity' => 'day',
            'channel' => null,
            'device' => null,
            'city' => null,
            'limit' => $spec['limit'] ?? 50,
        ];
    }
}
