<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Contracts;

/**
 * Vectores de texto para la búsqueda por significado (0.7.0, inteligencia.md §6.8). Lo implementa `MlTextEmbedder`
 * (el servicio de ML local, `hub/ml` `/v1/embed`, sin costo por consulta); `FakeTextEmbedder` en las pruebas.
 *
 * Nunca lanza: si no puede (apagado, el servicio no responde o el modelo está cargando), devuelve null y quien busca
 * sigue por palabras.
 */
interface TextEmbedder
{
    /** ¿Está encendida la búsqueda por significado y configurado el servicio? (no consulta la red) */
    public function enabled(): bool;

    /** El modelo con que se guardan los vectores: los de otro modelo se recalculan. */
    public function model(): string;

    /**
     * Vectores de norma 1, uno por texto, en el mismo orden.
     *
     * @param  list<string>  $texts
     * @param  'query'|'passage'  $kind
     * @return list<list<float>>|null
     */
    public function embed(array $texts, string $kind = 'passage', ?float $timeout = null): ?array;

    /** ¿Falló hace poco (no respondió o el modelo cargaba)? Sin consultar la red: lo que se recordó del último intento. */
    public function recentlyDown(): bool;

    /**
     * En qué está el servicio: `off` (apagada o sin servicio), `ready`, `loading`, `failed` o `down` (no responde).
     *
     * @return array{state: string, error: string|null}
     */
    public function status(): array;
}
