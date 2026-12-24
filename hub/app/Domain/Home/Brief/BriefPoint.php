<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

/**
 * Un punto de «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2): qué pasa, por qué importa y el botón que deja el arreglo listo.
 * Los textos ya vienen escritos y traducidos, con cifras calculadas por el código (principio 6).
 */
final readonly class BriefPoint
{
    /** Se está perdiendo dinero o un cliente ahora mismo. */
    public const LOSING = 'losing';

    /** Puede traer más ventas o más clientes. */
    public const GAIN = 'gain';

    /** Mejora algo que ya funciona. */
    public const IMPROVE = 'improve';

    /** De lo más urgente a lo menos. */
    public const URGENCIES = [self::LOSING, self::GAIN, self::IMPROVE];

    /** Qué hace el botón: dejar lista una campaña, contestar ahí mismo, prender una automatización, cambiarla o llevar al lugar. */
    public const FIXES = ['campaign', 'answer', 'flow', 'flow_change', 'link'];

    /**
     * @param  string  $key  estable: la misma cosa lleva siempre la misma clave (`flow_stopped:fl_…`). Con ella se descarta y se sabe si ya se avisó
     * @param  string  $group  entre los tres primeros solo sale un punto por grupo (`BriefSource::group()`)
     * @param  string  $urgency  uno de URGENCIES
     * @param  string  $title  qué pasa, con su cifra
     * @param  string  $why  por qué importa, en una línea
     * @param  string  $action  lo que dice el botón
     * @param  array{kind: string, to: string, payload?: array<string, mixed>}  $fix  uno de FIXES, a dónde lleva (dentro del negocio) y lo que necesita
     * @param  float|null  $magnitude  la cifra con la que se sabe si empeoró desde el último aviso
     * @param  float|null  $money  lo que está en juego, en la moneda del negocio (solo si sale de los datos)
     * @param  string|null  $ability  el permiso (`WorkspaceRole`) que hace falta para verlo; null, cualquiera que vea el Inicio
     * @param  bool  $dismissible  si se puede descartar (lo que está fallando no)
     * @param  bool  $noticeOnly  solo en el aviso de la mañana: en el Inicio ya se ve en otra parte
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $urgency,
        public string $title,
        public string $why,
        public string $action,
        public array $fix,
        public ?float $magnitude = null,
        public ?float $money = null,
        public ?string $ability = null,
        public bool $dismissible = true,
        public bool $noticeOnly = false,
    ) {}
}
