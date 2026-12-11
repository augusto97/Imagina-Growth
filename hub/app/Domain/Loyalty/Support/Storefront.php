<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use App\Domain\Loyalty\Models\LoyaltyProgram;

/**
 * El programa de puntos en la tienda (0.30.0, revisión de módulos W6, modulos.md M13): **la** lectura de
 * `loyalty_programs.storefront` (el botón flotante de recompensas y su lado) y lo que va en `rewards` de primer nivel de
 * `widgets.json` (api-connector.md §8.3). El botón sale solo con el programa activo y encendido; a la izquierda por
 * defecto, para no tapar el chat de la web ni el botón de WhatsApp.
 */
final class Storefront
{
    public const POSITIONS = ['left', 'right'];

    /** @return array{launcher: bool, position: string} */
    public static function of(?LoyaltyProgram $program): array
    {
        $s = is_array($program?->storefront) ? $program->storefront : [];
        $position = $s['position'] ?? null;

        return [
            'launcher' => (bool) ($s['launcher'] ?? false),
            'position' => is_string($position) && in_array($position, self::POSITIONS, true) ? $position : 'left',
        ];
    }

    /**
     * `rewards` de `widgets.json`, o null si no hay botón. Corre dentro del espacio de trabajo (`CurrentWorkspace::run`).
     *
     * @return array{position: string, label: string, currency_name: string}|null
     */
    public static function launcher(): ?array
    {
        $program = LoyaltyProgram::query()->first();
        if ($program === null || ! $program->isActive()) {
            return null;
        }
        $s = self::of($program);

        return $s['launcher'] ? ['position' => $s['position'], 'label' => __('Mis recompensas'), 'currency_name' => $program->currency_name] : null;
    }
}
