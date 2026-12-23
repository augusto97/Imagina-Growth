<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Blocks;

use App\Domain\Strategies\Support\StrategyContext;

/**
 * Un bloque que le da un cupón a cada persona (0.84.0, revisión N6): prender «Recupera carritos abandonados» daba el 10 % sin decirlo.
 * Antes de prender la estrategia se dice cuánto es y, si todavía no se ha creado, se cambia o se quita (`discount` al activar).
 */
interface GivesDiscount
{
    /**
     * El cupón que da: el que ya tiene, si existe, o el recomendado (`editable`: todavía se puede elegir). `null`: no da ninguno.
     *
     * @return array{percent: int|null, label: string, expires_in_days: int, removable: bool, editable: bool, to: string|null}|null
     */
    public function discount(StrategyContext $ctx): ?array;

    /**
     * La vista previa con otro porcentaje; con 0, sin el cupón ni los mensajes que lo anuncian.
     *
     * @return array<string, mixed>|null
     */
    public function previewWith(StrategyContext $ctx, int $percent): ?array;
}
