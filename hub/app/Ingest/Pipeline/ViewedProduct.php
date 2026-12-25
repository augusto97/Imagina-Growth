<?php

declare(strict_types=1);

namespace App\Ingest\Pipeline;

use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;

/**
 * El producto de una página vista, con el ID que conoce el hub (0.95.0, docs/diseno/en-cualquier-web.md §2). Una web sin nuestro plugin dice el número de su
 * plataforma, o ninguno; el archivo de productos trae otro (el de Google). Si la dirección está en el archivo manda ese, y así lo que la persona vio, lo que busca
 * el agente y lo que sale en los anuncios son el mismo producto. Si no está, se queda lo que dijo la página.
 *
 * Va antes que todo lo demás del evento, así que lo leen igual el perfil, las métricas y los flujos. El worker recuerda un minuto lo que ya buscó.
 */
final class ViewedProduct
{
    private const SECONDS = 60.0;

    private const MAX = 2000;

    /** @var array<string, array{0: string|null, 1: float}> */
    private array $known = [];

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public function apply(Site $site, array $envelope): array
    {
        $event = $envelope['event'] ?? '';
        if (! in_array($event, ['page.viewed', 'product.viewed'], true) || ($envelope['source']['type'] ?? '') !== 'browser' || ! $site->can(SiteCapabilities::PRODUCT_FEED)) {
            return $envelope;
        }
        $url = $envelope['context']['page']['url'] ?? null;
        $id = $this->at($site, ProductPage::key(is_string($url) ? $url : null));
        if ($id === null) {
            return $envelope;
        }
        if ($event === 'page.viewed') {
            $envelope['properties'] = ['page_type' => 'product', 'object_id' => $id, 'object_type' => 'product'] + (array) ($envelope['properties'] ?? []);
            $envelope['context']['page_type'] = 'product';
        } elseif (($envelope['properties']['product_id'] ?? null) !== $id) {
            $envelope['properties']['product_id'] = $id;
            unset($envelope['properties']['variation_id']); // es de la numeración de la plataforma
        }

        return $envelope;
    }

    private function at(Site $site, ?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        $slot = $site->id.':'.$key;
        if (isset($this->known[$slot]) && $this->known[$slot][1] > microtime(true) - self::SECONDS) {
            return $this->known[$slot][0];
        }
        if (count($this->known) >= self::MAX) {
            $this->known = [];
        }
        $id = ProductPage::at($site, $key)?->external_id;
        $this->known[$slot] = [$id === null ? null : (string) $id, microtime(true)];

        return $this->known[$slot][0];
    }
}
