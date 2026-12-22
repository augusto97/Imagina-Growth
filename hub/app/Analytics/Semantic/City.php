<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * La ciudad para comparar (0.76.0): la del pedido es la que escribió el comprador en su dirección y la de la visita sale de
 * la conexión a internet, así que la misma ciudad llega escrita distinto («Bogotá D.C.», «bogota»). Se comparan sin
 * tildes, mayúsculas, signos ni «D.C.».
 */
final class City
{
    /** Cuántas formas distintas de escribir una ciudad se tienen en cuenta (las de más pedidos). */
    private const MAX_SPELLINGS = 3000;

    /** Minúsculas, sin tildes, sin «D.C.» ni signos («Bogotá D.C.» = «bogota»). */
    public static function key(string $city): string
    {
        $c = mb_strtolower(trim($city));
        $c = (string) preg_replace('/\p{Mn}/u', '', \Normalizer::normalize($c, \Normalizer::FORM_D) ?: $c);
        $c = (string) preg_replace('/\b(d\.?\s?c\.?|distrito capital)$/u', '', $c);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $c));
    }

    /** La misma regla de `key()` para una columna de ClickHouse. */
    public static function clickhouseKey(string $column): string
    {
        return "trimBoth(replaceRegexpAll(replaceRegexpOne(translateUTF8(lowerUTF8(trimBoth(toString({$column}))), 'áàäâãéèëêíìïîóòöôõúùüûñç', 'aaaaaeeeeiiiiooooouuuunc'), '\\\\b(d\\\\.?\\\\s?c\\\\.?|distrito capital)$', ''), '[^a-z0-9]+', ' '))";
    }

    /**
     * Las ciudades con pedidos del negocio, de más a menos, cada una una sola vez con la forma en que más se escribe.
     *
     * @return list<array{city: string, orders: int}>
     */
    public static function withOrders(Workspace $workspace, string $search = '', int $limit = 30): array
    {
        $search = self::key($search);
        $found = array_filter(self::map($workspace), fn (int|string $key) => $search === '' || str_contains((string) $key, $search), ARRAY_FILTER_USE_KEY);

        return array_values(array_map(fn (array $c) => ['city' => $c['city'], 'orders' => $c['orders']], array_slice($found, 0, $limit)));
    }

    /**
     * Todas las formas en que está escrita la ciudad en los pedidos del negocio (y la que se pidió).
     *
     * @return list<string>
     */
    public static function spellings(Workspace $workspace, string $city): array
    {
        return array_values(array_unique([$city, ...(self::map($workspace)[self::key($city)]['names'] ?? [])]));
    }

    /** @return array<array-key, array{city: string, orders: int, names: list<string>}> por `key()`; se arma una vez por hora */
    private static function map(Workspace $workspace): array
    {
        return MetricQueryRunner::rememberHourly($workspace, 'cities', function () use ($workspace): array {
            $rows = DB::table('orders')->where('workspace_id', $workspace->id)->where('shipping_city', '<>', '')
                // Con la intercalación de la tabla, «Bogotá» y «BOGOTA» serían el mismo grupo y no se sabría cuál se escribe más.
                ->groupByRaw('city')->selectRaw('shipping_city COLLATE utf8mb4_bin AS city, COUNT(*) AS n')
                ->orderByDesc('n')->orderBy('city')->limit(self::MAX_SPELLINGS)->get();
            $out = [];
            foreach ($rows as $row) {
                $name = trim((string) $row->city);
                $key = self::key($name);
                if ($key === '') {
                    continue;
                }
                $out[$key] ??= ['city' => $name, 'orders' => 0, 'names' => []];
                $out[$key]['orders'] += (int) $row->n;
                $out[$key]['names'][] = (string) $row->city;
            }
            uasort($out, fn (array $a, array $b) => $b['orders'] <=> $a['orders']);

            return $out;
        });
    }
}
