<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\DecideSuggestion;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * Lo que se decide sobre una mejora (0.89.0, docs/diseno/se-mantiene-solo.md §4): nada cambia hasta que alguien dice que sí, quien va por la
 * mitad termina con la versión que tenía, y siempre se puede volver a como estaba.
 */
beforeEach(function () {
    $this->suggestionWorld();
    Http::preventStrayRequests();
});

/** Lo que hace la persona con la mejora. */
function decide($t, string $what, FlowSuggestion $suggestion): FlowSuggestion
{
    return $t->in(fn () => match ($what) {
        'apply', 'draft' => app(DecideSuggestion::class)->{$what}($t->ws, $suggestion->refresh(), $t->owner->id),
        'finish' => app(DecideSuggestion::class)->finish($t->ws, $suggestion->refresh()),
        'close' => app(DecideSuggestion::class)->close($suggestion->refresh()),
        default => app(DecideSuggestion::class)->{$what}($suggestion->refresh(), $t->owner->id),
    });
}

function refused($t, string $what, FlowSuggestion $suggestion): string
{
    try {
        decide($t, $what, $suggestion);
    } catch (InvalidFlow $e) {
        return $e->getMessage();
    }

    return '';
}

function sending($t, Flow $flow): Graph
{
    return $t->in(fn () => $flow->refresh()->currentVersion()->parsed());
}

/** Meta recibe el mensaje y lo deja en revisión. */
function metaReviews(): void
{
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '777', 'status' => 'PENDING'])]);
}

/** @return list<string> */
function auditOf($t): array
{
    return DB::table('audit_logs')->where('workspace_id', $t->ws->id)->where('action', 'like', 'flow.suggestion%')->orderBy('id')->pluck('action')->all();
}

describe('aplicar', function () {
    it('publica el cambio y quien va por la mitad termina con la versión que tenía', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $before = $flow->current_version_id;
        $halfway = $this->in(fn () => FlowRun::query()->where('flow_id', $flow->id)->first());
        $halfway->forceFill(['status' => 'waiting', 'exit_reason' => null, 'ended_at' => null, 'current_node_id' => 'w2'])->save();
        $suggestion = $this->suggest();

        decide($this, 'apply', $suggestion);

        $flow->refresh();
        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED)
            ->and($suggestion->applied_version_id)->toBe($flow->current_version_id)->not->toBe($before)
            ->and($suggestion->applied_at->toIso8601String())->toBe(now()->toIso8601String())
            ->and($suggestion->decided_by)->toBe($this->owner->id)
            ->and(array_keys(sending($this, $flow)->nodes))->toContain('wa1')
            ->and($flow->isActive())->toBeTrue()
            ->and($halfway->refresh()->flow_version_id)->toBe($before)
            ->and($this->in(fn () => $flow->draftVersion()))->toBeNull()
            ->and(auditOf($this))->toBe(['flow.suggestion_applied']);
        // Los que entran desde ahora, con el cambio.
        $entry = collect($this->in(fn () => app(TriggerIndex::class)->lookup($this->ws->id, 'cart.abandoned'))['start'] ?? [])->firstWhere('id', $flow->id);
        expect($entry['version_id'] ?? $flow->current_version_id)->toBe($flow->current_version_id);
    });

    it('dos clics la aplican una sola vez', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $suggestion = $this->suggest();
        decide($this, 'apply', $suggestion);
        $version = $flow->refresh()->current_version_id;

        expect(refused($this, 'apply', $suggestion))->toBe('Alguien de tu equipo ya decidió sobre esta mejora.')
            ->and($flow->refresh()->current_version_id)->toBe($version);
    });

    it('si Meta tiene que aprobar el mensaje, lo manda a revisión y no cambia nada hasta que lo apruebe', function () {
        metaReviews();
        $flow = $this->emailCart();
        $before = $flow->current_version_id;
        $suggestion = $this->suggest();
        Http::assertNothingSent(); // proponerla no manda nada

        decide($this, 'apply', $suggestion);

        Http::assertSentCount(1);
        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::WAITING)
            ->and($suggestion->applied_at)->toBeNull()
            ->and($flow->refresh()->current_version_id)->toBe($before)
            ->and($this->in(fn () => $flow->draftVersion()))->toBeNull()
            ->and(auditOf($this))->toBe(['flow.suggestion_waiting']);

        // Todavía en revisión: sigue esperando.
        decide($this, 'finish', $suggestion);
        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::WAITING)->and($suggestion->problem)->toBeNull();

        $this->travelTo(now()->addDays(2));
        $this->in(fn () => WaTemplate::query()->update(['status' => 'APPROVED']));
        decide($this, 'finish', $suggestion);

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED)
            ->and($suggestion->applied_at->toIso8601String())->toBe(now()->toIso8601String())
            ->and($flow->refresh()->current_version_id)->toBe($suggestion->applied_version_id)
            ->and(array_keys(sending($this, $flow)->nodes))->toContain('wa1');
    });

    it('si Meta lo rechaza dice por qué, y se puede cancelar', function () {
        metaReviews();
        $flow = $this->emailCart();
        $before = $flow->current_version_id;
        $suggestion = decide($this, 'apply', $this->suggest());
        $this->in(fn () => WaTemplate::query()->update(['status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT']));

        decide($this, 'finish', $suggestion);
        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::WAITING)->and($suggestion->problem)->toContain('Meta');

        decide($this, 'dismiss', $suggestion);
        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::DISMISSED)
            ->and($suggestion->problem)->toBeNull()
            ->and($flow->refresh()->current_version_id)->toBe($before);
    });

    it('si Meta no recibe el mensaje, lo dice y no queda nada a medias', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100]], 400)]);
        $flow = $this->emailCart();
        $suggestion = $this->suggest();

        expect(refused($this, 'apply', $suggestion))->toContain('Meta no aceptó la plantilla')
            ->and($suggestion->refresh()->status)->toBe(FlowSuggestion::OPEN)
            ->and($this->in(fn () => $flow->refresh()->draftVersion()))->toBeNull();
    });

    it('en pausa, espera a que la enciendan aunque Meta ya haya aprobado', function () {
        metaReviews();
        $flow = $this->emailCart();
        $before = $flow->current_version_id;
        $suggestion = decide($this, 'apply', $this->suggest());
        $this->in(fn () => WaTemplate::query()->update(['status' => 'APPROVED']));
        $this->in(fn () => app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::PAUSED));

        decide($this, 'finish', $suggestion);

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::WAITING)->and($flow->refresh()->current_version_id)->toBe($before);
    });

    it('no pisa lo que alguien cambió mientras Meta revisaba', function () {
        metaReviews();
        $flow = $this->emailCart();
        $suggestion = decide($this, 'apply', $this->suggest());
        $this->in(fn () => WaTemplate::query()->update(['status' => 'APPROVED']));
        $this->in(fn () => app(SaveFlow::class)->saveDraft($flow->refresh(), $flow->currentVersion()->graph));

        decide($this, 'finish', $suggestion);

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::EXPIRED)
            ->and($suggestion->problem)->toBe('La automatización cambió mientras Meta revisaba el mensaje, así que esta mejora no se publicó.')
            ->and($this->in(fn () => $flow->refresh()->draftVersion()))->not->toBeNull();
    });

    it('dice por qué no se puede si algo cambió desde que se propuso', function (Closure $change, string $says, string $status) {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $suggestion = $this->suggest();
        $this->in(fn () => $change($this, $flow->refresh()));
        $version = $flow->refresh()->current_version_id;

        expect(refused($this, 'apply', $suggestion))->toBe($says)
            ->and($suggestion->refresh()->status)->toBe($status)
            ->and($flow->refresh()->current_version_id)->toBe($version);
    })->with([
        'publicaron otra versión' => [function ($t, Flow $flow) {
            app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph);
            app(PublishFlow::class)->handle($flow->refresh());
        }, 'La automatización cambió desde que te propusimos esta mejora, así que ya no aplica.', 'expired'],
        'hay cambios sin publicar' => [fn ($t, Flow $flow) => app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph),
            'Esta automatización tiene cambios sin publicar. Publícalos y vuelve a intentarlo.', 'open'],
        'está apagada' => [fn ($t, Flow $flow) => app(ChangeFlowStatus::class)->handle($flow, Flow::PAUSED), 'Esta automatización está apagada. Enciéndela para aplicar la mejora.', 'open'],
    ]);
});

describe('ver y ajustar', function () {
    it('deja el cambio en el borrador sin tocar lo que está enviando', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $before = $flow->current_version_id;

        $suggestion = decide($this, 'draft', $this->suggest());

        expect($suggestion->status)->toBe(FlowSuggestion::DRAFTED)
            ->and($flow->refresh()->current_version_id)->toBe($before)
            ->and($this->in(fn () => array_keys($flow->draftVersion()->parsed()->nodes)))->toContain('wa1')
            ->and($this->in(fn () => app(SaveFlow::class)->issues($flow)))->toBe([])
            ->and(auditOf($this))->toBe(['flow.suggestion_drafted']);
    });

    it('publicado con el cambio, aunque lo hayan ajustado, cuenta como aplicada', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $suggestion = decide($this, 'draft', $this->suggest());
        $this->in(function () use ($flow) {
            $graph = $flow->refresh()->draftVersion()->graph;
            foreach ($graph['nodes'] as $i => $node) {
                $graph['nodes'][$i]['config'] = $node['id'] === 'w1' ? ['mode' => 'duration', 'duration' => ['value' => 2, 'unit' => 'hours']] : $node['config'];
            }
            app(SaveFlow::class)->saveDraft($flow, $graph);
            app(PublishFlow::class)->handle($flow->refresh(), $this->owner->id);
        });

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED)
            ->and($suggestion->applied_version_id)->toBe($flow->refresh()->current_version_id)
            ->and($suggestion->applied_at)->not->toBeNull()
            ->and(auditOf($this))->toBe(['flow.suggestion_drafted', 'flow.suggestion_applied']);
    });

    it('si al publicar ya no está el cambio, no hay nada que medir', function (Closure $undo) {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $suggestion = decide($this, 'draft', $this->suggest());
        $this->in(function () use ($flow, $undo) {
            app(SaveFlow::class)->saveDraft($flow->refresh(), $undo($flow));
            app(PublishFlow::class)->handle($flow->refresh());
        });

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::EXPIRED);
    })->with([
        'volvieron al de antes' => [fn (Flow $flow) => $flow->currentVersion()->graph],
    ]);

    it('un cambio que solo mueve una espera también se reconoce', function (int $hours, string $status) {
        $this->whatsappNumber(null);
        array_map($this->libraryTemplate(...), ['abandoned_cart_1', 'abandoned_checkout']);
        $flow = $this->handmade('cart.abandoned', ['w1' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 6, 'unit' => 'hours']]], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_1', 'kind' => 'marketing']],
            'w2' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'days']]], 'em2' => ['send_email', ['template_key' => 'abandoned_checkout', 'kind' => 'marketing']]]);
        $this->people($flow, 30, ['em1' => 'opened']);
        $suggestion = $this->suggest();
        expect($suggestion?->rule)->toBe('late');
        decide($this, 'draft', $suggestion);
        $this->in(function () use ($flow, $hours) {
            $graph = $flow->refresh()->draftVersion()->graph;
            foreach ($graph['nodes'] as $i => $node) {
                $graph['nodes'][$i]['position']['x'] = 40; // moverlo en el dibujo no es un cambio
                $graph['nodes'][$i]['config'] = $node['id'] === 'w1' ? ['mode' => 'duration', 'duration' => ['value' => $hours, 'unit' => 'hours']] : $node['config'];
            }
            app(SaveFlow::class)->saveDraft($flow, $graph);
            app(PublishFlow::class)->handle($flow->refresh());
        });

        expect($suggestion->refresh()->status)->toBe($status);
    })->with(['la dejó en dos horas' => [2, 'applied'], 'la devolvió a seis' => [6, 'expired']]);
});

it('no, gracias: queda igual y no vuelve', function () {
    $flow = $this->emailCart();
    $before = $flow->current_version_id;
    $suggestion = decide($this, 'dismiss', $this->suggest());

    $this->travelTo(now()->addDays(60));

    expect($suggestion->refresh()->status)->toBe(FlowSuggestion::DISMISSED)
        ->and($flow->refresh()->current_version_id)->toBe($before)
        ->and($this->suggest())->toBeNull()
        ->and(auditOf($this))->toBe(['flow.suggestion_dismissed']);
});

describe('después de aplicarla', function () {
    it('vuelve a como estaba, con los mismos pasos de antes', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $before = sending($this, $flow);
        $suggestion = decide($this, 'apply', $this->suggest());

        decide($this, 'revert', $suggestion);

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::REVERTED)
            ->and($suggestion->closed_at)->not->toBeNull()
            ->and(sending($this, $flow)->toArray())->toEqual($before->toArray())
            ->and($flow->refresh()->isActive())->toBeTrue()
            ->and(auditOf($this))->toBe(['flow.suggestion_applied', 'flow.suggestion_reverted']);
    });

    it('si después la cambiaron, no pisa ese trabajo', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $suggestion = decide($this, 'apply', $this->suggest());
        $this->in(function () use ($flow) {
            app(SaveFlow::class)->saveDraft($flow->refresh(), $flow->currentVersion()->graph);
            app(PublishFlow::class)->handle($flow->refresh());
        });
        $version = $flow->refresh()->current_version_id;

        expect(refused($this, 'revert', $suggestion))->toBe('Cambiaste la automatización después de aplicar esta mejora. Ábrela y elige la versión que quieres en «Versiones».')
            ->and($flow->refresh()->current_version_id)->toBe($version)
            ->and($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED);
    });

    it('deja el asunto nuevo para todos, sin la prueba', function () {
        $this->whatsappNumber(null);
        $this->libraryTemplate('post_purchase');
        $flow = $this->handmade('order.completed', ['em1' => ['send_email', ['template_key' => 'post_purchase', 'kind' => 'marketing']]]);
        $this->people($flow, 110, ['em1' => ''], ['ago' => 20]);
        $this->people($flow, 10, ['em1' => 'opened'], ['ago' => 20]);
        FakeAiGateway::install()->replyJson(['variants' => ['Tenemos algo para ti']]);
        $suggestion = decide($this, 'apply', $this->suggest());
        $applied = sending($this, $flow);
        expect(array_column($applied->nodes, 'type'))->toContain('ab_split');

        decide($this, 'keep', $suggestion);

        $now = sending($this, $flow);
        $subject = $this->in(fn () => Template::findByPublicId($now->node('em1')['config']['template_id'])->subject);
        expect(array_column($now->nodes, 'type'))->toBe(['trigger', 'send_email'])
            ->and($subject)->toBe('Tenemos algo para ti')
            ->and($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED)
            ->and($suggestion->applied_version_id)->toBe($flow->refresh()->current_version_id)
            ->and($suggestion->closed_at)->not->toBeNull()
            ->and(auditOf($this))->toBe(['flow.suggestion_applied', 'flow.suggestion_kept']);
    });
});

describe('dejarla para otro día', function () {
    it('descartar la que está en el borrador deja la automatización como estaba', function () {
        $flow = $this->emailCart();
        $this->libraryTemplate('wa_abandoned_cart_1');
        $suggestion = decide($this, 'draft', $this->suggest());
        // Alguien la probó antes de descartarla: esa prueba no se queda sin su versión.
        $test = $this->in(fn () => FlowRun::query()->where('flow_id', $flow->id)->first());
        $test->forceFill(['flow_version_id' => $suggestion->applied_version_id, 'trigger_key' => 'test:1'])->save();

        decide($this, 'dismiss', $suggestion);

        expect($suggestion->refresh()->status)->toBe(FlowSuggestion::DISMISSED)
            ->and($suggestion->applied_version_id)->toBeNull()
            ->and($this->in(fn () => $flow->refresh()->draftVersion()))->toBeNull()
            ->and($test->refresh()->flow_version_id)->toBe($flow->current_version_id)
            ->and(auditOf($this))->toBe(['flow.suggestion_drafted', 'flow.suggestion_dismissed']);
    });

    it('el mensaje que se creó para ella se archiva, salvo que ya lo usen en otra parte', function (string $status, Closure $use) {
        $this->whatsappNumber(null);
        $this->libraryTemplate('abandoned_cart_1');
        $flow = $this->handmade('cart.abandoned', ['em1' => ['send_email', ['template_key' => 'abandoned_cart_1', 'kind' => 'marketing']]]);
        $this->people($flow, 30, ['em1' => 'opened']);
        $suggestion = decide($this, 'draft', $this->suggest());
        $new = $this->in(fn () => Template::query()->whereNull('library_key')->sole());
        expect($suggestion->rule)->toBe('single_try')->and($new->status)->toBe('ready');
        $use($this, $new, $flow);

        decide($this, 'dismiss', $suggestion);

        expect($new->refresh()->status)->toBe($status)
            ->and($this->in(fn () => Template::query()->where('library_key', 'abandoned_cart_1')->sole()->status))->toBe('ready');
    })->with([
        'nadie más lo usa' => ['archived', fn () => null],
        'otra automatización lo envía' => ['ready', fn ($t, Template $new) => $t->handmade('cart.abandoned', ['em1' => ['send_email', ['template_id' => $new->publicId()]]])],
        'otra lo envía, aunque su borrador ya no lo trae' => ['ready', function ($t, Template $new, Flow $flow) {
            $other = $t->handmade('cart.abandoned', ['em1' => ['send_email', ['template_id' => $new->publicId()]]]);
            $t->in(fn () => app(SaveFlow::class)->saveDraft($other, $flow->currentVersion()->graph));
        }],
        'una campaña lo lleva' => ['ready', fn ($t, Template $new) => $t->in(fn () => Campaign::query()->create(['workspace_id' => $t->ws->id, 'name' => 'Navidad', 'channel' => 'email', 'template_id' => $new->id]))],
        'una campaña lo prueba contra otro' => ['ready', fn ($t, Template $new) => $t->in(fn () => Campaign::query()->create(['workspace_id' => $t->ws->id, 'name' => 'Navidad', 'channel' => 'email', 'variants' => [['key' => 'b', 'template_id' => $new->publicId()]]]))],
    ]);
});
