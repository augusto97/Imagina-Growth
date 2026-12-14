<?php

declare(strict_types=1);

namespace App\Support\Cache;

/**
 * Memoria de una sola petición de lectura (auditoría de rendimiento, docs/rendimiento.md): lo que una pantalla pide varias
 * veces con los mismos datos (las ventas del periodo de «Dinero generado», la configuración del agente, si la IA está
 * disponible, los equipos de una persona…) se calcula una vez.
 *
 * Solo guarda mientras está encendida, y la enciende **únicamente** `MemoizeSafeRequests` en las peticiones GET y HEAD de
 * la API, que la apaga y la vacía al responder. En un job, un comando, una prueba que llama directo o una petición que
 * escribe (POST, PUT, PATCH, DELETE) siempre calcula de nuevo, así nada guardado sobrevive a un cambio ni pasa de un job
 * de Horizon al siguiente. Además es `scoped`: Laravel la renueva entre jobs.
 *
 * Cada `bucket` guarda hasta `$maxKeys` claves (las más viejas salen primero) y `$keep` decide si un valor se guarda (por
 * ejemplo, una lista demasiado grande no). Quien escribe dentro de una petición de lectura borra lo suyo con `forget`.
 */
final class RequestMemo
{
    private bool $enabled = false;

    /** @var array<string, array<string, mixed>> */
    private array $buckets = [];

    public static function current(): self
    {
        return app(self::class);
    }

    public function enable(): void
    {
        $this->enabled = true;
    }

    /** La apaga y la vacía. */
    public function disable(): void
    {
        $this->enabled = false;
        $this->buckets = [];
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $compute
     * @param  (callable(T): bool)|null  $keep
     * @return T
     */
    public function remember(string $bucket, string $key, callable $compute, int $maxKeys = 32, ?callable $keep = null): mixed
    {
        if (! $this->enabled) {
            return $compute();
        }
        if ($this->has($bucket, $key)) {
            return $this->buckets[$bucket][$key];
        }
        $value = $compute();
        if ($keep === null || $keep($value)) {
            $this->put($bucket, $key, $value, $maxKeys);
        }

        return $value;
    }

    public function has(string $bucket, string $key): bool
    {
        return $this->enabled && array_key_exists($key, $this->buckets[$bucket] ?? []);
    }

    /** Lo guardado (null si no hay nada o está apagada; para distinguir un null guardado, `has`). */
    public function get(string $bucket, string $key): mixed
    {
        return $this->has($bucket, $key) ? $this->buckets[$bucket][$key] : null;
    }

    /** Guarda (si está encendida) y saca las claves más viejas del bucket pasadas las `$maxKeys`. */
    public function put(string $bucket, string $key, mixed $value, int $maxKeys = 32): void
    {
        if (! $this->enabled) {
            return;
        }
        unset($this->buckets[$bucket][$key]);
        $this->buckets[$bucket][$key] = $value;
        while (count($this->buckets[$bucket]) > max(1, $maxKeys)) {
            unset($this->buckets[$bucket][array_key_first($this->buckets[$bucket])]);
        }
    }

    /** Borra una clave o, sin clave, todo el bucket. */
    public function forget(string $bucket, ?string $key = null): void
    {
        if ($key === null) {
            unset($this->buckets[$bucket]);

            return;
        }
        unset($this->buckets[$bucket][$key]);
    }
}
