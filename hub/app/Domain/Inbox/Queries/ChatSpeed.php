<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Ulid;

/**
 * Qué tan rápido van los chats (0.10.3, revisión de la instalación): de los mensajes de la bandeja y del agente de las
 * últimas 24 h, por proveedor, la mediana y el percentil 90 de tres tramos, en segundos:
 *
 * - `arrival`: desde que el proveedor recibió el mensaje del cliente hasta que llegó al hub (lo pone el proveedor);
 * - `queue`: desde que alguien envió en la bandeja hasta que el hub se lo entregó al proveedor (las colas del servidor). Los segundos en
 *   que se podía deshacer (0.88.0) no cuentan: `quota_at` dice cuándo salió hacia la fila;
 * - `delivery`: desde que el proveedor lo recibió hasta que llegó al celular del cliente (el proveedor; en Imagina Whats
 *   incluye su ritmo humanizado y sus horas silenciosas).
 *
 * Toda la plataforma, sin datos de contactos: solo tiempos. Lee como mucho `LIMIT` filas por el rango de la llave
 * primaria (los ID son ULID, ordenados por tiempo), sin recorrer la tabla.
 */
final class ChatSpeed
{
    public const LIMIT = 3000;

    /** @return array<string, array{arrival: array{p50: int, p90: int, n: int}|null, queue: array{p50: int, p90: int, n: int}|null, delivery: array{p50: int, p90: int, n: int}|null}> */
    public function lastDay(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $from = self::ulidFloor($now->subDay());
        $rows = DB::table('messages')->where('id', '>=', $from)->where('source_type', 'inbox')->whereNotNull('provider')
            ->orderByDesc('id')->limit(self::LIMIT)
            ->get(['provider', 'direction', 'created_at', 'queued_at', 'quota_at', 'sent_at', 'delivered_at']);
        $spans = [];
        foreach ($rows as $row) {
            $provider = (string) $row->provider;
            if ($row->direction === 'in') {
                self::add($spans, $provider, 'arrival', $row->queued_at, $row->created_at);
            } else {
                self::add($spans, $provider, 'queue', $row->quota_at ?? $row->created_at, $row->sent_at);
                self::add($spans, $provider, 'delivery', $row->sent_at, $row->delivered_at);
            }
        }
        $out = [];
        foreach ($spans as $provider => $kinds) {
            $out[$provider] = [
                'arrival' => self::summary($kinds['arrival'] ?? []),
                'queue' => self::summary($kinds['queue'] ?? []),
                'delivery' => self::summary($kinds['delivery'] ?? []),
            ];
        }
        ksort($out);

        return $out;
    }

    /** El ULID más bajo de ese instante (los ID se guardan en mayúsculas). */
    public static function ulidFloor(CarbonImmutable $at): string
    {
        return substr((string) new Ulid(Ulid::generate($at->toDateTimeImmutable())), 0, 10).str_repeat('0', 16);
    }

    /** @param array<string, array<string, list<int>>> $spans */
    private static function add(array &$spans, string $provider, string $kind, mixed $start, mixed $end): void
    {
        if ($start === null || $end === null) {
            return;
        }
        $seconds = CarbonImmutable::parse((string) $end)->getTimestamp() - CarbonImmutable::parse((string) $start)->getTimestamp();
        // Un reloj del proveedor adelantado da negativos: cuentan como al instante.
        $spans[$provider][$kind][] = max(0, $seconds);
    }

    /**
     * @param  list<int>  $values
     * @return array{p50: int, p90: int, n: int}|null
     */
    private static function summary(array $values): ?array
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $at = fn (float $q): int => $values[(int) min(count($values) - 1, max(0, (int) ceil($q * count($values)) - 1))];

        return ['p50' => $at(0.5), 'p90' => $at(0.9), 'n' => count($values)];
    }
}
