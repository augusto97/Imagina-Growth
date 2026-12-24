<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Portable\PortableExporter;

/**
 * Una mejora frente a la pieza de un cliente (0.94.0, docs/diseno/para-la-agencia.md §2): lo que recibió, cómo quedó ese día, lo que tiene hoy y
 * lo que trae la versión nueva, con los pasos llamados como en su cuenta. De aquí sale qué entra ({@see PieceMerge}), cómo queda
 * ({@see PieceBundle}) y qué se le dice a la agencia ({@see PieceWords}).
 *
 * @phpstan-import-type Plan from PieceMerge
 * @phpstan-import-type Row from PieceWords
 *
 * @phpstan-type Trace array{bundle: array<string, mixed>, raw: array<string, mixed>, templates: array<string, array<string, mixed>>, ids: array<string, string>, who: array<string, list<string>>}
 */
final readonly class Landing
{
    /**
     * @param  Trace  $trace  su pieza de hoy ({@see PortableExporter::trace})
     * @param  array<string, mixed>  $received  la versión que recibió
     * @param  array<string, mixed>  $new  la versión nueva
     * @param  array<string, string>  $base  las huellas de como quedó al llegar
     * @param  array<string, string>  $aliases  pasos de la agencia que en ese cliente llevan otro número
     */
    private function __construct(public array $trace, public array $received, public array $new, public array $base, public array $aliases) {}

    /**
     * @param  Trace  $trace
     * @param  array<string, mixed>  $received
     * @param  array<string, mixed>  $new
     * @param  array<string, string|null>|null  $delta
     * @param  array<string, string>  $aliases
     */
    public static function of(array $trace, array $received, array $new, ?array $delta = null, array $aliases = []): self
    {
        if (($trace['bundle']['kind'] ?? null) === 'flow') {
            $aliases += self::taken($received, $new, $trace['bundle'], $aliases);
        }
        $received = PieceBundle::renamed($received, $aliases);

        return new self($trace, $received, PieceBundle::renamed($new, $aliases), PieceMerge::base(PieceParts::hashes($received), $delta), $aliases);
    }

    /** @return Plan */
    public function plan(bool $replace = false): array
    {
        return PieceMerge::plan(PieceParts::hashes($this->received), $this->base, $this->trace['bundle'], $this->new, $replace);
    }

    /**
     * Su paquete con lo que entra.
     *
     * @param  Plan  $plan
     * @return array<string, mixed>
     */
    public function merged(array $plan): array
    {
        return PieceBundle::with($this->trace['bundle'], PieceBundle::tagged($this->new, 'new:'), $plan['take']);
    }

    /**
     * Con qué comparar la próxima vez: lo que quedó distinto de la versión nueva sin contar lo que sigue siendo suyo.
     *
     * @param  Plan  $plan
     * @param  array<string, string>  $now  las huellas de como quedó
     * @return array<string, string|null>
     */
    public function delta(array $plan, array $now): array
    {
        $version = PieceParts::hashes($this->new);

        return PieceMerge::delta($version, PieceMerge::rebase(PieceParts::hashes($this->received), $this->base, $version, $now, array_values(array_diff($plan['mine'], $plan['take']))));
    }

    /**
     * Lo que cambió él.
     *
     * @param  Plan  $plan
     * @return list<Row>
     */
    public function mine(array $plan): array
    {
        return PieceWords::rows($this->received, $this->trace['bundle'], $plan['mine']);
    }

    /**
     * Lo que trae la mejora.
     *
     * @return list<Row>
     */
    public function brings(): array
    {
        return PieceWords::rows($this->received, $this->new);
    }

    /**
     * Lo que cambiaron los dos: se queda lo suyo.
     *
     * @param  Plan  $plan
     * @return list<Row>
     */
    public function kept(array $plan): array
    {
        return PieceWords::rows($this->trace['bundle'], $this->new, $plan['kept']);
    }

    /**
     * Lo que cambia en su cuenta.
     *
     * @param  Plan  $plan
     * @return list<Row>
     */
    public function changes(array $plan): array
    {
        return $plan['take'] === [] ? [] : PieceWords::rows($this->trace['bundle'], $this->merged($plan));
    }

    /**
     * La agencia agrega «n5» y ese cliente ya tenía un «n5» suyo: el de la agencia toma otro número ahí, y se recuerda.
     *
     * @param  array<string, mixed>  $received
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $has
     * @param  array<string, string>  $aliases
     * @return array<string, string>
     */
    private static function taken(array $received, array $new, array $has, array $aliases): array
    {
        $ids = fn (array $bundle): array => array_map(strval(...), array_column(array_filter((array) ($bundle['item']['graph']['nodes'] ?? []), 'is_array'), 'id'));
        [$was, $next, $mine] = [$ids($received), $ids($new), $ids($has)];
        $used = [...$was, ...$next, ...$mine, ...array_values($aliases)];
        $out = [];
        foreach ($next as $id) {
            if (isset($aliases[$id]) || in_array($id, $was, true) || ! in_array($id, $mine, true) || $id === PieceParts::triggerId($new)) {
                continue;
            }
            for ($n = 1; in_array('n'.$n, $used, true); $n++);
            $used[] = $out[$id] = 'n'.$n;
        }

        return $out;
    }
}
