<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitLedger;
use App\Domain\Onboarding\Kits\KitRun;

/**
 * Una parte de un oficio (0.89.0, docs/diseno/se-mantiene-solo.md §5.3): las situaciones, las etiquetas, el embudo… `items` compara
 * lo que trae con lo que el negocio ya tiene; `apply` crea **solo** lo que esa lista dice que falta; y `undo` quita lo que creó y
 * nadie tocó. Así lo que se muestra antes y lo que se hace después no pueden decir cosas distintas.
 *
 * Todo queda en borrador, apagado o por aprobar: ninguna parte le escribe a un cliente, publica ni manda nada a Meta.
 *
 * @phpstan-import-type Entry from KitLedger
 */
abstract class KitPart
{
    abstract public function key(): string;

    /** El módulo del plan sin el que no sirve, o null. */
    public function module(): ?string
    {
        return null;
    }

    /** @return list<KitItem> */
    abstract public function items(KitRun $run): array;

    /**
     * Agrega lo que falta. Corre dentro de una transacción: si algo falla, no queda a medias.
     *
     * @return list<KitItem> lo que se hizo con cada cosa
     */
    abstract public function apply(KitRun $run): array;

    /**
     * Quita, de lo que creó, lo que nadie tocó.
     *
     * @param  list<Entry>  $entries
     * @return list<string> cómo se llama lo que se queda porque alguien lo cambió o ya se usa
     */
    abstract public function undo(KitRun $run, array $entries): array;

    /** ¿Cambia algo que el equipo ya usa todos los días? Entonces no viene elegida: solo se aplica si la persona la marca. */
    public function optional(KitRun $run): bool
    {
        return false;
    }

    /** Lo que conviene saber antes de aplicarla, o null. */
    public function notice(KitRun $run): ?string
    {
        return null;
    }

    /**
     * @param  array<string, string|null>  $texts  etiqueta → texto (los vacíos no salen)
     * @return list<array{label: string|null, text: string}>
     */
    protected static function detail(array $texts): array
    {
        $out = [];
        foreach ($texts as $label => $text) {
            if ($text !== null && trim($text) !== '') {
                $out[] = ['label' => $label !== '' ? $label : null, 'text' => $text];
            }
        }

        return $out;
    }
}
