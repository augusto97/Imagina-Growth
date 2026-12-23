<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\Flow;
use Illuminate\Database\Eloquent\Builder;

/**
 * Las automatizaciones que el negocio ya tiene de la biblioteca (0.84.0, revisión M11): una por cada una lista. Si de antes
 * quedaron varias, cuenta la que está trabajando: la activa, la que espera a Meta, la que está en pausa y, al final, un
 * borrador. Una archivada no cuenta: se puede volver a instalar.
 */
final class LibraryCopies
{
    public static function find(string $key): ?Flow
    {
        return self::query()->where('template_key', $key)->first();
    }

    /** @return array<string, string> la clave de la biblioteca con el id interno de la que ya existe */
    public static function ids(): array
    {
        return self::query()->get(['id', 'template_key'])->unique('template_key')->pluck('id', 'template_key')->map(fn ($id) => (string) $id)->all();
    }

    /** @return Builder<Flow> */
    private static function query(): Builder
    {
        return Flow::query()->whereNotNull('template_key')->where('status', '!=', Flow::ARCHIVED)
            ->orderByRaw('case when status = ? then 0 when waiting_since is not null then 1 when status = ? then 2 else 3 end', [Flow::ACTIVE, Flow::PAUSED])
            ->orderBy('id');
    }
}
