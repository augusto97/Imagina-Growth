<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Support\SiteKeys;

/**
 * El **mismo** sitio en otra dirección (0.84.0, docs/api-connector.md §3.3 y §4.3): conserva sus claves públicas, sus pedidos y
 * sus clientes, y cambia su dirección, la de las órdenes y los dominios. La de antes queda anotada como anterior: si algo sigue
 * llegando de ahí, se pregunta otra vez. Quien la usa ya tiene el sitio bloqueado dentro de una transacción.
 *
 * Si el cambio lo hizo el hub solo (`$auto`, `MoveEvidence`), queda anotado hasta que alguien lo confirme, y mientras tanto el
 * navegador de las visitas de la dirección de antes sigue valiendo.
 */
final class RelocateSite
{
    /**
     * @param  string|null  $auto  por qué se cambió solo, sin que nadie lo dijera
     * @return SiteAddress|null la fila de la dirección nueva, si ya se conocía (puede tener datos esperando)
     */
    public function handle(Site $site, StoreAddress $to, ?string $restUrl = null, ?string $auto = null): ?SiteAddress
    {
        $from = StoreAddress::parse($site->url);
        if ($from !== null && ! $from->same($to)) {
            $former = SiteAddress::query()->firstOrNew(['site_id' => $site->id, 'address_key' => $from->key()]);
            $former->forceFill([
                'workspace_id' => $site->workspace_id, 'address' => $from->label(), 'url' => $from->url, 'status' => SiteAddress::FORMER,
                'first_seen_at' => $former->first_seen_at ?? $site->connected_at ?? now(), 'last_seen_at' => $site->last_seen_at, 'former_at' => now(), 'alerted_at' => null,
            ])->save();
        }
        $address = SiteAddress::query()->where('site_id', $site->id)->where('address_key', $to->key())->first();
        $address?->forceFill(['status' => SiteAddress::CURRENT, 'former_at' => null, 'lost_events' => 0, 'lost_from' => null, 'decided_at' => now()])->save();

        $site->forceFill([
            'address_auto' => $auto === null || $from === null ? null
                : ['from' => $from->label(), 'url' => $from->url, 'rest_url' => $site->rest_url, 'reason' => $auto, 'at' => now()->toIso8601String()],
            'address_seen_at' => now(),
            'url' => $to->url, 'host' => SiteKeys::host($to->url) ?? $to->host, 'rest_url' => $restUrl ?? $to->restUrl($site->rest_url),
        ]);
        $site->forceFill(['domains' => $this->domains($site)])->save();

        return $address;
    }

    /**
     * Los dominios de la tienda: el suyo, los de las direcciones que también lo son (los usa el navegador de sus visitas) y el de
     * antes mientras nadie confirme un cambio que se hizo solo.
     *
     * @return list<string>
     */
    public function domains(Site $site): array
    {
        $allowed = $site->exists ? SiteAddress::query()->where('site_id', $site->id)->where('status', SiteAddress::ALLOWED)->orderBy('created_at')->pluck('url')
            ->map(fn (mixed $url): ?string => SiteKeys::host((string) $url))->all() : [];
        $domains = [];
        foreach (array_filter([$site->host, ...$allowed, SiteKeys::host((string) ($site->address_auto['url'] ?? ''))]) as $host) {
            array_push($domains, $host, 'www.'.$host);
        }

        return array_values(array_unique($domains));
    }
}
