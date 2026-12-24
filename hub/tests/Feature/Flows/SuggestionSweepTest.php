<?php

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Suggestions\Proposal;
use App\Domain\Flows\Suggestions\ProposeSuggestion;
use App\Domain\Flows\Support\InvalidFlow;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * Todas las reglas sobre todos los recorridos de la biblioteca, como quedan con los dos canales, solo con WhatsApp y solo con correo: lo que se
 * proponga se publica sin errores, no cambia ningún paso que no diga que cambia y deja la automatización como el dueño la tenía.
 */
it('lo que propone se publica sin errores y conserva lo demás', function (bool $whatsapp, bool $email, array $expected) {
    $this->suggestionWorld();
    if (! $email) {
        $this->noEmail();
    }
    $found = [];
    foreach (FlowLibrary::all() as $definition) {
        if (! is_array($definition['graph'] ?? null)) {
            continue;
        }
        DB::beginTransaction();
        try {
            $flow = $this->libraryFlow($definition['key'], $whatsapp, $email, ['holdout_pct' => 10]);
        } catch (InvalidFlow) {
            DB::rollBack(); // sin ese canal no se puede encender

            continue;
        }
        $sends = $this->in(fn () => $flow->currentVersion()->parsed()->nodesOfType('send_whatsapp', 'send_email'));
        $got = array_fill_keys(array_column($sends, 'id'), '');
        $this->people($flow, 119, $got, ['ago' => 20, 'whatsapp' => true]);
        $first = collect($sends)->firstWhere('type', 'send_whatsapp') ?? $sends[0] ?? null;
        if ($first !== null) {
            $this->people($flow, 6, [$first['id'] => $first['type'] === 'send_email' ? 'opened' : 'replied'], ['ago' => 10, 'whatsapp' => true]);
        }
        foreach (ProposeSuggestion::RULES as $class) {
            $proposal = $this->propose(new $class, $flow);
            if ($proposal === null) {
                continue;
            }
            DB::beginTransaction();
            $found[$proposal->rule][] = $definition['key'];
            $before = $this->in(fn () => $flow->refresh()->currentVersion()->parsed());
            $settings = [$flow->trigger, $flow->goal, $flow->reentry_policy, $flow->exclusions, $flow->holdout_pct, $flow->name, $flow->status];
            if ($proposal->rule === 'no_opens') {
                $proposal = $proposal->with(templates: [['subject' => 'Otro asunto'] + $proposal->templates[0]]);
            }
            $after = $this->published($proposal);
            expectSameButMarked($definition['key'].' · '.$proposal->rule, $before, $after, $proposal);
            $flow->refresh();
            expect([$flow->trigger, $flow->goal, $flow->reentry_policy, $flow->exclusions, $flow->holdout_pct, $flow->name, $flow->status])->toEqual($settings);
            DB::rollBack();
        }
        DB::rollBack();
    }

    expect(array_map(fn (array $keys): int => count($keys), $found))->toEqual($expected);
})->with([
    'los dos canales' => [true, true, ['unseen_replies' => 18, 'idle_last' => 8, 'no_opens' => 4]],
    'solo WhatsApp' => [true, false, ['unseen_replies' => 18, 'idle_last' => 5, 'single_try' => 1]],
    'solo correo' => [false, true, ['missing_channel' => 22, 'no_opens' => 34, 'idle_last' => 8, 'late' => 1, 'single_try' => 1]],
]);

/** Los pasos que la propuesta no nombra quedan igual, y los que nombra son los que de verdad cambiaron. */
function expectSameButMarked(string $what, Graph $before, Graph $after, Proposal $proposal): void
{
    $marks = $proposal->edit->marks();
    $plain = fn (array $node): array => [$node['type'], array_diff_key($node['config'], ['template_id' => 1])];
    expect(array_values(array_diff(array_keys($after->nodes), array_keys($before->nodes))))->toEqualCanonicalizing($marks['added'], $what.': nuevos')
        ->and(array_values(array_diff(array_keys($before->nodes), array_keys($after->nodes))))->toEqualCanonicalizing($marks['removed'], $what.': quitados');
    foreach (array_intersect_key($before->nodes, $after->nodes) as $id => $node) {
        if (! in_array($id, $marks['changed'], true)) {
            expect($plain($after->nodes[$id]))->toEqual($plain($node), "{$what}: {$id} cambió sin decirlo");
        }
    }
}
