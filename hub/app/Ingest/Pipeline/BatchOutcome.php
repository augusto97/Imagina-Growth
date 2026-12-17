<?php

declare(strict_types=1);

namespace App\Ingest\Pipeline;

/** Resultado de procesar un lote: qué escribir en ClickHouse y qué confirmar. */
final class BatchOutcome
{
    /** @var list<array<string, mixed>> */
    public array $eventRows = [];

    /** @var list<array<string, mixed>> */
    public array $identityRows = [];

    /** @var list<string> claves de dedupe que se marcan después de escribir */
    public array $dedupeKeys = [];

    /** @var array<string, true> las de eventos del navegador: viven menos (F1, `igr-public.ingest.browser_dedupe_ttl_seconds`) */
    public array $browserDedupeKeys = [];

    /** @var list<string> IDs del stream que se confirman (XACK) después de escribir */
    public array $ackIds = [];

    public int $processed = 0;

    public int $duplicates = 0;

    public int $rejected = 0;
}
