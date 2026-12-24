<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Says\SaidQuotes;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\TriggerData;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Str;

/**
 * Modo prueba (modulos.md M09): recorre el borrador (o la versión vigente) con
 * los datos de un contacto real, sin esperas, y los mensajes van a quien prueba
 * (su correo y el teléfono que escriba). No cuenta en la analítica, no emite
 * eventos ni crea cupones reales. Lo que traería el comienzo (el carrito, la cita…)
 * va de ejemplo: a la prueba nadie llegó por él (0.84.0, revisión M17).
 */
final class StartTestRun
{
    public function __construct(private readonly EnterFlow $enter, private readonly FlowEngine $engine) {}

    /**
     * @return array{run: FlowRun, steps: list<array<string, mixed>>}
     *
     * @throws InvalidFlow
     */
    public function handle(Flow $flow, User $tester, ?Contact $contact, ?string $phone): array
    {
        $version = $flow->draftVersion() ?? $flow->currentVersion() ?? throw new InvalidFlow(['graph' => [__('Todavía no tiene pasos.')]]);
        $contact ??= Contact::query()->whereNull('merged_into_id')->orderByDesc('last_seen_at')->first();
        if ($contact === null) {
            throw new InvalidFlow(['contact_id' => [__('Necesitas al menos un contacto para probar con datos reales.')]]);
        }
        $editing = (clone $flow)->forceFill($flow->editing());
        $run = $this->enter->handle($flow, $contact->id, 'test:'.Str::ulid(), [
            'trigger' => $editing->triggerEvent() ?? WatchRule::name($editing->trigger) ?? (string) ($editing->trigger['type'] ?? 'manual'),
            'props' => [],
            '_test' => array_filter(['email' => $tester->email, 'phone' => $phone !== null && $phone !== '' ? $phone : null, 'user_id' => $tester->id,
                'data' => array_values(array_diff(TriggerData::of($editing->trigger) ?? TemplateNeeds::DATA, ['cupon']))]),
        ], test: true, version: $version);
        if ($run === null) {
            throw new InvalidFlow(['graph' => [__('Agrega el primer paso para poder probarla.')]]);
        }
        $this->engine->advance($run->id);
        $done = FlowRunStep::query()->where('run_id', $run->id)->orderBy('id')->get();
        // «Si el cliente dice…» (0.93.0): la frase en la que se apoyó, leída de su mensaje.
        $quotes = SaidQuotes::of($done->mapWithKeys(fn (FlowRunStep $s): array => [$s->id => ((array) $s->details)['said'] ?? null])->all());
        $steps = $done->map(fn (FlowRunStep $s) => ['node_id' => $s->node_id, 'outcome' => $s->outcome, 'details' => array_intersect_key((array) $s->details,
            array_flip(['branch', 'reason', 'channel', 'variant', 'result', 'message_id', 'code', 'error', 'says', 'ai_reason'])) + (isset($quotes[$s->id]) ? ['quote' => $quotes[$s->id]] : [])])->all();

        return ['run' => $run->refresh(), 'steps' => array_values($steps)];
    }
}
