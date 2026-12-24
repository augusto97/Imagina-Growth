<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

/**
 * La hoja de un arreglo (0.89.0, docs/diseno/se-mantiene-solo.md §2.4), ya en palabras: qué va a pasar, sus cifras, cómo se ve, lo que se
 * puede elegir y los botones. La pinta el panel igual para cualquier tipo de punto; lo que no aplica, no se manda. Un botón que no está aquí
 * no se puede tocar tampoco por la API (`Fixes`).
 */
final readonly class FixSheet
{
    /**
     * @param  string  $title  qué queda hecho («Campaña para quienes no han vuelto»)
     * @param  string|null  $summary  una frase
     * @param  list<array{key: string, label: string, value: string, hint?: string|null}>  $figures  a cuántas personas, cuánto cuesta, cuándo sale
     * @param  array<string, mixed>|null  $preview  el mensaje como lo verá el cliente: `{kind: email, subject, preheader, html}`, `{kind: whatsapp, text, footer, buttons}` o el de una estrategia (`Previews`)
     * @param  list<string>  $steps  cómo funciona, en pasos
     * @param  list<array{label: string, before: string, after: string}>  $changes  el antes y el después de un cambio
     * @param  array<string, mixed>|null  $question  la pregunta del agente que se contesta ahí mismo (`AgentQuestionController::present`)
     * @param  array<string, mixed>|null  $discount  el cupón que da y si se puede cambiar o quitar (`StrategyDiscount`, `InsightDiscount`)
     * @param  list<array{name: string, label: string, value: string, options: list<array{value: string, label: string}>}>  $choices  lo que se puede elegir; con otra opción se vuelve a preparar
     * @param  list<string>  $notes  lo que conviene saber antes de aprobar
     * @param  array{text: string, action?: array{label: string, to?: string, mode?: string}|null}|null  $blocked  por qué no se puede aprobar y cómo se arregla (a dónde ir o la acción)
     * @param  array{label: string}|null  $approve
     * @param  array{label: string, to?: string}|null  $edit  «Cambiar»: con `to` abre ese lugar; sin él, deja el borrador y lo abre
     * @param  array{label: string}|null  $request  «Dejársela a quien administra», para quien no puede aprobar
     * @param  array{label: string}|null  $decline
     * @param  array<string, string|int|float|null>  $watch  las cifras que, si cambian desde que se abrió, se vuelven a mostrar antes de aprobar
     * @param  float  $tolerance  cuánto puede moverse una de esas cifras sin avisar (0.05 = 5 %), si sale de una muestra
     * @param  array<string, mixed>  $data  lo que `act` necesita y ya se calculó; no sale del servidor
     * @param  array<string, mixed>  $keep  lo que se guarda si se la dejan a quien administra, para que quien la apruebe vea lo mismo (`HomeBriefFix::kept`)
     * @param  bool  $writing  el texto todavía no es el definitivo: el panel vuelve a pedir la hoja con `write` y la IA lo escribe una sola vez
     */
    public function __construct(
        public string $title,
        public ?string $summary = null,
        public array $figures = [],
        public ?array $preview = null,
        public array $steps = [],
        public array $changes = [],
        public ?array $question = null,
        public ?array $discount = null,
        public array $choices = [],
        public array $notes = [],
        public ?array $blocked = null,
        public ?array $approve = null,
        public ?array $edit = null,
        public ?array $request = null,
        public ?array $decline = null,
        public array $watch = [],
        public float $tolerance = 0.0,
        public array $data = [],
        public array $keep = [],
        public bool $writing = false,
    ) {}

    /** ¿La hoja ofrece ese botón? Con algo que lo frena no se aprueba; sí se puede cambiar, dejar de lado o hacer lo que lo destraba. */
    public function offers(string $mode): bool
    {
        return match ($mode) {
            'approve' => $this->approve !== null && $this->blocked === null,
            'request' => $this->request !== null && $this->blocked === null,
            'edit' => $this->edit !== null && ! isset($this->edit['to']),
            'decline' => $this->decline !== null,
            default => ($this->blocked['action']['mode'] ?? null) === $mode,
        };
    }

    /**
     * ¿Son las mismas cifras que la persona vio al abrirla?
     *
     * @param  array<string, mixed>  $seen
     */
    public function sameAs(array $seen): bool
    {
        foreach ($this->watch as $name => $now) {
            $before = $seen[$name] ?? null;
            if (is_int($now) || is_float($now)) {
                if (! is_numeric($before) || abs((float) $before - $now) > max(0.0001, $this->tolerance * max(abs((float) $before), abs($now)))) {
                    return false;
                }
            } elseif ((string) $now !== (is_scalar($before) ? (string) $before : '')) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> como sale de la API: sin `data` ni `keep`, y con `seen`, lo que el panel devuelve al aprobar */
    public function present(): array
    {
        return [
            'title' => $this->title, 'summary' => $this->summary, 'figures' => $this->figures, 'preview' => $this->preview, 'steps' => $this->steps, 'changes' => $this->changes,
            'question' => $this->question, 'discount' => $this->discount, 'choices' => $this->choices, 'notes' => $this->notes, 'blocked' => $this->blocked,
            'approve' => $this->approve, 'edit' => $this->edit, 'request' => $this->request, 'decline' => $this->decline, 'writing' => $this->writing, 'seen' => $this->watch,
        ];
    }
}
