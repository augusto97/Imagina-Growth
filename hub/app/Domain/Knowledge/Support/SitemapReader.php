<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

/**
 * «Traer páginas de mi web»: las de un sitio, primero las páginas y luego entradas, productos y otros tipos; nunca autores,
 * etiquetas ni categorías. Solo del mismo dominio y sin archivos (PDF, imágenes). Dónde se buscan lo decide `SiteSearch`.
 */
final class SitemapReader
{
    public function __construct(private readonly WebFetcher $fetcher) {}

    /**
     * @param  string  $address  la dirección del sitio o la de su mapa
     * @param  string|null  $restUrl  la de la API de WordPress que dio el plugin al conectarse
     */
    public function find(string $address, ?string $restUrl = null, int $limit = 200): SitePages
    {
        return (new SiteSearch($this->fetcher, $address, $limit))->run($restUrl);
    }
}
