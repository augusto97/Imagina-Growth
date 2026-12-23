<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use Illuminate\Support\Collection;

/**
 * Las otras direcciones de una tienda para el panel (0.84.0), primero las que esperan respuesta, con lo que parece ser cada una
 * y por qué. La sugerencia nunca decide sola.
 */
final class SiteAddressView
{
    private const LIMIT = 20;

    /** @return list<array<string, mixed>> */
    public static function for(Site $site): array
    {
        /** @var Collection<int, SiteAddress> $rows */
        $rows = SiteAddress::query()->where('site_id', $site->id)->where('status', '!=', SiteAddress::CURRENT)
            ->orderByRaw("status = 'pending' DESC")->orderByDesc('last_seen_at')->limit(self::LIMIT)->get();

        return array_values($rows->map(function (SiteAddress $a) use ($site): array {
            [$suggestion, $reason] = $a->status === SiteAddress::PENDING ? self::suggestion($site, $a) : [null, null];

            return [
                'id' => $a->publicId(),
                'address' => $a->address,
                'url' => $a->url,
                'status' => $a->status,
                'first_seen_at' => $a->first_seen_at->toIso8601String(),
                'last_seen_at' => $a->last_seen_at?->toIso8601String(),
                'former_at' => $a->former_at?->toIso8601String(),
                'decided_at' => $a->decided_at?->toIso8601String(),
                'held_events' => $a->held_events,
                'held_days' => (int) config('igr.ingest.held_days'),
                // Si nadie responde y la de siempre se calla un día, se sigue en esta y se avisa.
                'moves_alone' => MoveEvidence::eligible($a),
                'suggestion' => $suggestion,
                'reason' => $reason,
            ];
        })->all());
    }

    /**
     * El cambio que se hizo solo y nadie ha confirmado, para decir qué pasó y cómo devolverlo.
     *
     * @return array{id: string, address: string, from: string, reason: string, at: string}|null
     */
    public static function moved(Site $site): ?array
    {
        $auto = $site->address_auto;
        $url = $auto !== null ? StoreAddress::parse($site->url) : null;
        $row = $url !== null ? SiteAddress::query()->where('site_id', $site->id)->where('address_key', $url->key())->first() : null;

        return $auto === null || $row === null ? null
            : ['id' => $row->publicId(), 'address' => $row->address, 'from' => $auto['from'], 'reason' => $auto['reason'], 'at' => $auto['at']];
    }

    /**
     * Lo que parece ser: `copy`, `moved` o null si no se sabe, y el motivo que se muestra.
     *
     * @return array{0: 'copy'|'moved'|null, 1: 'test_address'|'store_was_test'|'former'|'store_sends'|'store_stopped'|null}
     */
    public static function suggestion(Site $site, SiteAddress $address): array
    {
        $seen = StoreAddress::parse($address->url, $address->environment);
        $store = StoreAddress::parse($site->url);
        $test = $seen?->looksLikeTest() ?? false;
        $storeTest = $store?->looksLikeTest() ?? false;
        if ($test && ! $storeTest) {
            return ['copy', 'test_address'];
        }
        if ($address->former_at !== null) {
            return ['copy', 'former'];
        }
        if ($storeTest && ! $test) {
            return ['moved', 'store_was_test']; // Se conectó en una dirección temporal y luego se publicó en la definitiva.
        }
        // La fila de un sitio que ya existía empieza con «vista» el día que se actualizó: vale si el sitio también habló.
        $storeSeen = $site->last_seen_at === null ? null : ($site->address_seen_at?->min($site->last_seen_at) ?? $site->last_seen_at);
        $first = $address->first_seen_at;
        // «Sigue enviando sus datos» solo si es cierto ahora: con la misma regla de la salud (`address_instead`).
        $silent = $storeSeen === null || ($storeSeen->lessThan(now()->subHours(SiteHealth::SERVER_LAG_HOURS)) && $address->last_seen_at?->greaterThan($storeSeen) === true);
        if (! $silent && $storeSeen->greaterThan($first->copy()->addHours(2))) {
            // «tienda.co» y «tienda.mx» enviando a la vez pueden ser la misma tienda en dos países: no se sugiere nada.
            return $seen !== null && $store !== null && self::brand($seen) === self::brand($store) && $seen->path === $store->path ? [null, null] : ['copy', 'store_sends'];
        }
        if ($address->last_seen_at !== null && $address->last_seen_at->greaterThan($first->copy()->addHours(3)) && ($storeSeen === null || $storeSeen->lessThan($first))) {
            return ['moved', 'store_stopped'];
        }

        return [null, null];
    }

    /** El nombre del dominio sin su terminación: `tienda` de `tienda.co`, `tienda.com.mx` o `tienda.mx`. */
    private static function brand(StoreAddress $address): string
    {
        $labels = explode('.', $address->host);

        return implode('.', array_filter($labels, fn (string $label, int $i): bool => $i === 0 || ($i < count($labels) - 1 && ! in_array($label, ['com', 'net', 'org', 'co', 'gob', 'edu'], true)), ARRAY_FILTER_USE_BOTH));
    }
}
