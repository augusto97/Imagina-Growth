<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Trials;

use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Una prueba de «Pruébala con tus chats» (0.93.0): por dónde va y qué encontró. Vive una hora en la caché, solo con los códigos de los mensajes y en
 * qué parte está la frase: el texto se lee del chat al mostrarlo.
 */
final class Trial
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Empezó otra prueba: esta ya no sigue. */
    public const REPLACED = 'replaced';

    /** Las que puede hacer un negocio en un día. */
    public const PER_DAY = 10;

    private const SECONDS = 3600;

    /**
     * @param  list<array{contact: string, ids: list<string>}>  $left  los que faltan por leer
     * @param  list<array{0: string, 1: int, 2: int}>  $yes  [mensaje, desde, largo]
     * @param  list<string>  $no  el mensaje de cada uno que no lo dijo, primero los que más se parecen
     */
    private function __construct(
        public readonly string $id,
        public readonly string $workspaceId,
        public readonly string $phrase,
        public readonly string $userId,
        public string $status = self::RUNNING,
        public array $left = [],
        public int $found = 0,
        public int $total = 0,
        public int $read = 0,
        public array $yes = [],
        public array $no = [],
        public ?string $failed = null,
    ) {}

    /** Empieza otra: la anterior de esa persona deja de correr. */
    public static function start(string $workspaceId, string $phrase, string $userId): self
    {
        $trial = new self(strtolower((string) Str::ulid()), $workspaceId, $phrase, $userId);
        Cache::put(self::current($workspaceId, $userId), $trial->id, self::SECONDS);
        $trial->save();

        return $trial;
    }

    public static function find(string $workspaceId, string $id): ?self
    {
        $data = Cache::get(self::key($workspaceId, $id));

        return is_array($data) ? new self(...$data) : null;
    }

    public function save(): void
    {
        Cache::put(self::key($this->workspaceId, $this->id), get_object_vars($this), self::SECONDS);
    }

    public function end(string $status, ?string $failed = null): void
    {
        $this->status = $status;
        $this->failed = $failed;
        $this->left = [];
        $this->save();
    }

    /** ¿Sigue siendo la que esa persona está mirando? */
    public function isCurrent(): bool
    {
        return Cache::get(self::current($this->workspaceId, $this->userId)) === $this->id;
    }

    /** Aparta una de las pruebas de hoy; false si ya no quedan. */
    public static function take(Workspace $workspace): bool
    {
        $key = self::day($workspace);
        Cache::add($key, 0, 86400 + 3600);
        if ((int) Cache::increment($key) <= self::PER_DAY) {
            return true;
        }
        Cache::decrement($key);

        return false;
    }

    /** No alcanzó a leer nada: no cuenta. */
    public static function giveBack(Workspace $workspace): void
    {
        if ((int) Cache::get(self::day($workspace), 0) > 0) {
            Cache::decrement(self::day($workspace));
        }
    }

    public static function left(Workspace $workspace): int
    {
        return max(0, self::PER_DAY - (int) Cache::get(self::day($workspace), 0));
    }

    private static function day(Workspace $workspace): string
    {
        return RedisKey::for($workspace->id, 'says:trials:'.now()->setTimezone((string) ($workspace->timezone ?: 'America/Bogota'))->toDateString());
    }

    private static function key(string $workspaceId, string $id): string
    {
        return RedisKey::for($workspaceId, 'says:trial:'.$id);
    }

    private static function current(string $workspaceId, string $userId): string
    {
        return RedisKey::for($workspaceId, 'says:trial-of:'.$userId);
    }
}
