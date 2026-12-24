<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Home\Brief\BriefPoint;
use Illuminate\Contracts\Container\Container;

/** Quién deja listo el arreglo de cada punto, entre los que registró cada módulo (`FixHandler::TAG`; 0.89.0). Si nadie sabe, el botón lleva al lugar. */
final class FixHandlers
{
    public function __construct(private readonly Container $app) {}

    public function for(BriefPoint $point): ?FixHandler
    {
        if ($point->fix['kind'] === 'link') {
            return null;
        }
        foreach ($this->all() as $handler) {
            if ($handler->handles($point)) {
                return $handler;
            }
        }

        return null;
    }

    /** Quien hizo un arreglo, para deshacerlo: el punto ya no está, así que se busca por su clase. */
    public function named(string $class): ?FixHandler
    {
        foreach ($this->all() as $handler) {
            if ($handler::class === $class) {
                return $handler;
            }
        }

        return null;
    }

    /** Qué hace el botón de ese punto en el panel: abrir su hoja o, si nadie sabe arreglarlo, llevar al lugar. */
    public function kind(BriefPoint $point): string
    {
        return $this->for($point) === null ? 'link' : $point->fix['kind'];
    }

    /** @return iterable<FixHandler> */
    private function all(): iterable
    {
        return $this->app->tagged(FixHandler::TAG);
    }
}
