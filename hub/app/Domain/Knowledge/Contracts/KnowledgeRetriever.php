<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Contracts;

use App\Domain\Knowledge\Data\KnowledgeHit;

/**
 * Busca en la biblioteca de un espacio de trabajo los trozos que mejor responden una pregunta (la herramienta
 * `search_knowledge` del agente). Desde la 0.7.0 lo implementa `HybridRetriever`: por palabras (`KeywordRetriever`,
 * FULLTEXT de MariaDB sobre el texto normalizado) y por significado (vectores del servicio de ML local, `TextEmbedder`),
 * mezcladas por rangos; sin el servicio es la búsqueda por palabras. Ninguna cuesta por consulta. Se liga en
 * `App\Domain\SalesAgent\ModuleServiceProvider`; el agente no cambia.
 */
interface KnowledgeRetriever
{
    /** @return list<KnowledgeHit> los mejores primero (como mucho `$limit`) */
    public function search(string $workspaceId, string $query, int $limit = 4): array;
}
