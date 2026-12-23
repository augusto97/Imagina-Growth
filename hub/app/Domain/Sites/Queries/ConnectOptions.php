<?php

declare(strict_types=1);

namespace App\Domain\Sites\Queries;

use App\Domain\Commerce\Models\Order;
use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Models\Site;
use Illuminate\Support\Collection;

/**
 * Qué se está conectando (0.84.0, docs/api-connector.md §3.3): una dirección que ya se conoce se reconecta sin preguntar; una
 * nueva, en un negocio que ya tiene o tuvo otra tienda, puede ser la misma en otra dirección. También cuentan las que se
 * quitaron: sus ventas siguen en el negocio y volver a importarlas las duplicaba.
 */
final class ConnectOptions
{
    private const MAX = 10;

    /** El sitio que ya tiene esa dirección: primero los que no se quitaron y el conectado más reciente. */
    public static function known(StoreAddress $address): ?Site
    {
        return self::sites()->first(fn (Site $site): bool => $address->belongsTo($site));
    }

    /** @return array{known: bool, candidates: list<array<string, mixed>>} */
    public function handle(?string $siteUrl): array
    {
        $address = StoreAddress::parse($siteUrl);
        if ($address !== null && self::known($address) !== null) {
            return ['known' => true, 'candidates' => []];
        }
        $sites = self::sites()->filter(fn (Site $site): bool => $site->connected_at !== null)->take(self::MAX);
        $orders = $sites->isEmpty() ? collect() : Order::query()->whereIn('site_id', $sites->pluck('id'))->where('status', '<>', 'trash')
            ->selectRaw('site_id, COUNT(*) AS n')->groupBy('site_id')->pluck('n', 'site_id');

        return ['known' => false, 'candidates' => array_values($sites->map(fn (Site $site): array => [
            'id' => $site->publicId(),
            'name' => $site->name,
            'address' => StoreAddress::parse($site->url)?->label() ?? $site->host,
            'platform' => $site->platform,
            'status' => $site->status,
            'removed' => $site->removed_at !== null,
            'last_event_at' => $site->last_event_at?->toIso8601String(),
            'orders' => (int) ($orders[$site->id] ?? 0),
        ])->all())];
    }

    /** @return Collection<int, Site> */
    private static function sites(): Collection
    {
        return Site::query()->orderByRaw('removed_at IS NULL DESC')->orderByDesc('connected_at')->get();
    }
}
