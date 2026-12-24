<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use WeakMap;

/**
 * ¿Solo presta servicios? (0.91.0) La ficha del agente ya llama distinto a dos de sus partes en ese caso: «Dónde atiendes» en vez de «Envíos» y
 * «Cancelaciones» en vez de «Cambios». La página de ayuda pregunta igual, y empieza con temas que no hablan de envíos ni de pedidos. Quien vende y
 * además atiende es una tienda. Se averigua una vez por negocio en cada petición, y solo si hace falta.
 */
final class HelpAudience
{
    /** @var WeakMap<Workspace, bool>|null */
    private static ?WeakMap $known = null;

    public static function services(Workspace $workspace): bool
    {
        self::$known ??= new WeakMap;

        return self::$known[$workspace] ??= app(CurrentWorkspace::class)->run($workspace, fn (): bool => StrategyContext::for($workspace)->businessType() === 'services');
    }
}
