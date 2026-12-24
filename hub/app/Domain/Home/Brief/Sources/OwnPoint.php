<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Intelligence\Insights\Money;

/** Un punto de las fuentes del Inicio (0.89.0), con sus textos de `lang/es/brief.php` (`points.<tipo>`): qué pasa, por qué importa y qué hace el botón. */
final class OwnPoint
{
    /**
     * @param  array{kind: string, to: string, payload?: array<string, mixed>}  $fix
     * @param  int|null  $count  la cifra del título, que también dice si empeoró
     * @param  array<string, string>  $params  marcadores de los textos
     */
    public static function make(string $kind, string $group, string $urgency, array $fix, ?int $count = null, array $params = [], ?string $key = null, ?string $why = null, ?float $money = null,
        ?string $ability = null, bool $dismissible = true, bool $noticeOnly = false, string $variant = ''): BriefPoint
    {
        // «1.579 clientes», con su separador de miles.
        $params += $count !== null ? ['count' => Money::number($count)] : [];

        return new BriefPoint(
            key: $key ?? $kind, group: $group, urgency: $urgency,
            title: trans_choice('brief.points.'.$kind.'.title', $count ?? 1, $params),
            why: $why ?? __('brief.points.'.$kind.'.why'.$variant, $params),
            action: trans_choice('brief.points.'.$kind.'.action', $count ?? 1),
            fix: $fix, magnitude: $count !== null ? (float) $count : null, money: $money, ability: $ability, dismissible: $dismissible, noticeOnly: $noticeOnly,
        );
    }
}
