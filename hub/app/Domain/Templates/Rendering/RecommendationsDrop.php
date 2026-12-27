<?php

declare(strict_types=1);

namespace App\Domain\Templates\Rendering;

use App\Domain\Commerce\Contracts\RecommendationService;
use App\Domain\Commerce\Data\RecommendationContext;
use App\Domain\Templates\Queries\EmailCatalog;
use Keepsuit\Liquid\Attributes\Cache;
use Keepsuit\Liquid\Drop;

/**
 * `recomendaciones.para_ti`, `recomendaciones.mas_vendidos` y
 * `recomendaciones.tendencia` (modulos.md M08). Perezoso: solo consulta si la
 * plantilla lo usa. Desde la Fase 3 sale del motor de recomendaciones de M16
 * (RecommendationService) con el primer sitio conectado del espacio de trabajo:
 * «para ti» es la afinidad del contacto (sin lo que ya compró); sin contacto o
 * sin historial, los más vendidos. Cada producto con la tarjeta de `EmailCatalog::liquidCard`.
 */
final class RecommendationsDrop extends Drop
{
    private const LIMIT = 8;

    /** @param array<string, mixed> $own la moneda y la configuración regional del negocio (`TemplateVariables::register`) */
    public function __construct(
        private readonly string $workspaceId,
        private readonly ?string $contactId,
        private readonly bool $escape,
        private readonly array $own,
    ) {}

    /** @return list<array<string, mixed>> */
    #[Cache]
    public function masVendidos(): array
    {
        return $this->present('best_sellers_category', null);
    }

    /** @return list<array<string, mixed>> */
    #[Cache]
    public function paraTi(): array
    {
        return $this->present('para_ti', $this->contactId);
    }

    /** @return list<array<string, mixed>> */
    #[Cache]
    public function tendencia(): array
    {
        return $this->present('trending', null);
    }

    /** @return list<array<string, mixed>> */
    private function present(string $kind, ?string $contactId): array
    {
        $site = EmailCatalog::site($this->workspaceId);
        if ($site === null) {
            return [];
        }
        $products = app(RecommendationService::class)->recommend($kind, new RecommendationContext(siteId: $site['id'], contactId: $contactId), self::LIMIT);

        return array_map(fn (array $p) => EmailCatalog::liquidCard($p, $this->escape, $this->own), $products);
    }
}
