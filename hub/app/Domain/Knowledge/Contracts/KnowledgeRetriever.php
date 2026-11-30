<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Contracts;

use App\Domain\Knowledge\Data\KnowledgeHit;

/**
 * Busca en la biblioteca de un espacio de trabajo los trozos que mejor responden una pregunta (la herramienta
 * `search_knowledge` del agente). Hoy lo implementa `KeywordRetriever` (FULLTEXT de MariaDB sobre el texto
 * normalizado, sin costo por consulta).
 *
 * **Para agregar búsqueda por significado** (`VectorRetriever`, docs/inteligencia.md §6.8): con MariaDB 11.8 se suma
 * una columna `embedding VECTOR(n)` a `knowledge_chunks` con su índice `VECTOR INDEX`, se calcula el vector de cada
 * trozo en `ProcessKnowledgeSource` con un proveedor de embeddings (un contrato `Embeddings` aparte, con su costo en
 * `ai_usage`) y el de la pregunta al buscar; se ordena por `VEC_DISTANCE_COSINE` y se mezcla con el puntaje por
 * palabras. Se registra aquí en lugar del actual (`App\Domain\SalesAgent\ModuleServiceProvider`); el agente no cambia.
 */
interface KnowledgeRetriever
{
    /** @return list<KnowledgeHit> los mejores primero (como mucho `$limit`) */
    public function search(string $workspaceId, string $query, int $limit = 4): array;
}
