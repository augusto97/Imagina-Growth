<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetSnapshot;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * La copia de una pestaña que consulta el agente (0.90.0, docs/diseno/conexiones-abiertas.md §2.3): Google deja 300 lecturas por minuto en
 * **toda** la plataforma, y una pregunta en un chat no puede costar una.
 *
 * - Se lee una vez cada cinco minutos (`FRESH`) aunque pregunten cien chats a la vez: uno lee con el candado y los demás esperan esa lectura.
 *   «Leer ahora» (`refresh`) la pide otra vez.
 * - Si Google no contesta, la de hace menos de una hora sirve (`KEEP`): quien la usa dice de cuándo es (`SheetSnapshot::minutes`). A Google
 *   no se le insiste durante un minuto. Si la hoja ya no está o quitaron el permiso, no: ahí la copia se borra.
 * - Va cifrada: trae también las columnas que el negocio no deja decir. Nunca pasa de 512 KB; si no cabe, quedan las primeras filas y se dice.
 */
final class SheetCopy
{
    /** Segundos que se usa sin volver a leer. */
    public const FRESH = 300;

    /** Y los que se guarda por si Google no contesta. */
    public const KEEP = 3600;

    /** Las filas de datos que se leen, y las columnas. */
    public const MAX_ROWS = 5000;

    public const MAX_COLUMNS = 30;

    public const MAX_BYTES = 512 * 1024;

    /** Una lectura de hace menos segundos que estos es la de ahora: otra diría lo mismo. */
    private const JUST_READ = 5;

    /** Segundos sin insistirle a Google después de una falla. */
    private const REST = 60;

    /** @param int $wait segundos que un chat espera la lectura de otro */
    public function __construct(private readonly SheetsApi $sheets, private readonly int $wait = 8) {}

    /** @throws SheetsError */
    public function read(string $workspaceId, string $fileId, int $tabId): SheetSnapshot
    {
        $key = self::key($workspaceId, $fileId, $tabId);
        $copy = self::stored($key);
        if ($copy !== null && self::fresh($copy)) {
            return $copy;
        }
        try {
            return $this->once($key, function () use ($key, $workspaceId, $fileId, $tabId): SheetSnapshot {
                $copy = self::stored($key);
                if ($copy !== null && self::fresh($copy)) {
                    return $copy;
                }
                $down = Cache::get($key.':down');

                return is_string($down) ? throw new SheetsError($down) : $this->fetch($key, $workspaceId, $fileId, $tabId);
            });
        } catch (SheetsError $e) {
            return $copy !== null && ! $e->needsSomeone() ? $copy : throw $e;
        }
    }

    /** La lee ya, aunque haya una copia. @throws SheetsError */
    public function refresh(string $workspaceId, string $fileId, int $tabId): SheetSnapshot
    {
        $key = self::key($workspaceId, $fileId, $tabId);

        return $this->once($key, fn (): SheetSnapshot => $this->fetch($key, $workspaceId, $fileId, $tabId));
    }

    /** Una lectura más nueva que esa: la de otro chat, si ya la hizo, o una de ahora. @throws SheetsError */
    public function newer(string $workspaceId, string $fileId, int $tabId, SheetSnapshot $than): SheetSnapshot
    {
        $key = self::key($workspaceId, $fileId, $tabId);

        return $this->once($key, function () use ($key, $workspaceId, $fileId, $tabId, $than): SheetSnapshot {
            $copy = self::stored($key);
            if ($copy !== null && $copy->at->greaterThan($than->at)) {
                return $copy;
            }

            return $than->at->greaterThan(CarbonImmutable::now()->subSeconds(self::JUST_READ)) ? $than : $this->fetch($key, $workspaceId, $fileId, $tabId);
        });
    }

    /** Cambió algo en la hoja o se dejó de usar. */
    public static function forget(string $workspaceId, string $fileId, int $tabId): void
    {
        $key = self::key($workspaceId, $fileId, $tabId);
        Cache::forget($key);
        Cache::forget($key.':down');
    }

    /** @param callable(): SheetSnapshot $read */
    private function once(string $key, callable $read): SheetSnapshot
    {
        try {
            return Cache::lock($key.':lock', 40)->block($this->wait, $read);
        } catch (LockTimeoutException) {
            throw new SheetsError('connection');
        }
    }

    private function fetch(string $key, string $workspaceId, string $fileId, int $tabId): SheetSnapshot
    {
        try {
            // Una fila y una columna de más: así se sabe si quedó algo por fuera. La primera es la de los títulos.
            $rows = $this->sheets->rows($workspaceId, $fileId, $tabId, self::MAX_ROWS + 2, self::MAX_COLUMNS + 1);
        } catch (SheetsError $e) {
            if ($e->needsSomeone()) {
                Cache::forget($key);
            } else {
                Cache::put($key.':down', $e->reason, min(self::REST, $e->retryAfter ?? self::REST));
            }
            throw $e;
        }
        Cache::forget($key.':down');
        $wide = array_filter($rows, fn (array $row): bool => trim($row[self::MAX_COLUMNS] ?? '') !== '') !== [];
        $copy = new SheetSnapshot(
            array_map(fn (array $row): array => array_map(SheetText::cell(...), array_slice($row, 0, self::MAX_COLUMNS)), array_slice($rows, 0, self::MAX_ROWS + 1)),
            CarbonImmutable::now(), count($rows) > self::MAX_ROWS + 1, $wide,
        );

        return self::store($key, $copy);
    }

    private static function store(string $key, SheetSnapshot $copy): SheetSnapshot
    {
        while (true) {
            $packed = Crypt::encryptString((string) gzcompress((string) json_encode(['at' => $copy->at->getTimestamp(), 'cut' => $copy->cut, 'wide' => $copy->wide, 'rows' => $copy->rows],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 6));
            if (strlen($packed) <= self::MAX_BYTES || count($copy->rows) < 2) {
                Cache::put($key, $packed, self::KEEP);

                return $copy;
            }
            $keep = max(1, (int) floor(count($copy->rows) * self::MAX_BYTES / strlen($packed) * 0.95));
            $copy = new SheetSnapshot(array_slice($copy->rows, 0, $keep), $copy->at, true, $copy->wide);
        }
    }

    private static function stored(string $key): ?SheetSnapshot
    {
        $packed = Cache::get($key);
        if (! is_string($packed)) {
            return null;
        }
        try {
            $data = json_decode((string) gzuncompress(Crypt::decryptString($packed)), true, 8, JSON_THROW_ON_ERROR);

            return new SheetSnapshot(array_values((array) $data['rows']), CarbonImmutable::createFromTimestamp((int) $data['at']), (bool) $data['cut'], (bool) $data['wide']);
        } catch (Throwable) {
            return null;   // de otra versión o con otra clave de la app: se lee otra vez
        }
    }

    private static function fresh(SheetSnapshot $copy): bool
    {
        return $copy->at->greaterThan(CarbonImmutable::now()->subSeconds(self::FRESH));
    }

    private static function key(string $workspaceId, string $fileId, int $tabId): string
    {
        return RedisKey::for($workspaceId, 'sheet:'.sha1($fileId).':'.$tabId);
    }
}
