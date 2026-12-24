<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Una sola cosa a la vez en cada hoja: escribir lo pendiente (`SheetWriter`) o lo que cambia una persona desde la pantalla. */
final class ExportLock
{
    /** Respaldo si el proceso muere sin soltarlo. */
    private const SECONDS = 150;

    /** Cuánto espera una persona a que termine lo que se está escribiendo. */
    private const WAIT = 12;

    public static function of(SheetLink $link): Lock
    {
        return Cache::lock(RedisKey::for($link->workspace_id, 'sheets:write:'.$link->id), self::SECONDS);
    }

    /**
     * Lo que hace una persona: espera su turno y lo hace con la hoja como quedó.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public static function wait(SheetLink $link, Closure $do): mixed
    {
        $lock = self::of($link);
        for ($tries = 0; ! $lock->get(); $tries++) {
            if ($tries >= self::WAIT * 4) {
                throw new ConflictHttpException((string) __('sheets.writing'));
            }
            Sleep::for(250)->milliseconds();
        }
        try {
            $link->refresh();

            return $do();
        } finally {
            $lock->release();
        }
    }
}
