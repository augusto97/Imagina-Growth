<?php

declare(strict_types=1);

namespace App\Domain\Templates\Rendering;

use App\Domain\Templates\Queries\EmailCatalog;
use Keepsuit\Liquid\Attributes\Cache;
use Keepsuit\Liquid\Drop;

/**
 * `catalogo.novedades`, `catalogo.en_oferta` y `catalogo.categoria_<id>` (modulos.md M08, «Carrusel de productos»,
 * 0.34.0): el catálogo de la tienda al enviar, el mismo para todos los destinatarios. Perezoso: solo consulta si la
 * plantilla lo usa, y cada lista una vez por render. Sale de `EmailCatalog` con el `workspace_id` del render.
 */
final class CatalogDrop extends Drop
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $categories = [];

    /** @param array<string, mixed> $own la moneda y la configuración regional del negocio (`TemplateVariables::register`) */
    public function __construct(
        private readonly string $workspaceId,
        private readonly bool $escape,
        private readonly array $own,
    ) {}

    /** @return list<array<string, mixed>> */
    #[Cache]
    public function novedades(): array
    {
        return EmailCatalog::cards($this->workspaceId, 'novedades', $this->escape, $this->own);
    }

    /** @return list<array<string, mixed>> */
    #[Cache]
    public function enOferta(): array
    {
        return EmailCatalog::cards($this->workspaceId, 'en_oferta', $this->escape, $this->own);
    }

    /** `categoria_<id>`: los productos de una categoría de la tienda. */
    protected function liquidMethodMissing(string $name): mixed
    {
        if (EmailCatalog::categoryOf($name) === null) {
            return parent::liquidMethodMissing($name);
        }

        return $this->categories[$name] ??= EmailCatalog::cards($this->workspaceId, $name, $this->escape, $this->own);
    }
}
