<?php

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Support\RuleMoves;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * Un chat no cambia de manos por reglas más de tres veces en el día del negocio (0.93.0), sumando todas las automatizaciones y «al que lleva
 * mucho esperando, pásalo a otra persona». A la tercera se queda donde está y quien administra se entera una vez, con las reglas que lo pasaron.
 */

beforeEach(function () {
    $this->waitingWorld();
    $this->ana = $this->seller('Ana');
    $this->luis = $this->seller('Luis');
    $this->marta = $this->seller('Marta');
});

/** Si nadie contesta en esos minutos, a otra persona. */
function rmvPass(object $test, string $name, int $minutes)
{
    return $test->waitingFlow($test->watchOf('chat_unanswered', $minutes, 'minutes'), [['id' => 'pass', 'type' => 'assign_agent', 'config' => ['mode' => 'other']]], ['name' => $name]);
}

function rmvMoves(object $test, $chat): int
{
    return count($test->history($chat, RuleMoves::EVENT));
}

it('cuatro reglas en el mismo minuto: a la tercera se queda donde está y quien administra recibe un solo aviso', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin);
    foreach (['Primera' => 10, 'Segunda' => 11, 'Tercera' => 12, 'Cuarta' => 13] as $name => $minutes) {
        rmvPass($this, $name, $minutes);
    }
    $chat = $this->waitingChat(0, ['assignee_id' => $this->ana->id]);
    $this->later(14);

    expect(rmvMoves($this, $chat))->toBe(3)->and(count($this->history($chat, 'assigned')))->toBe(3);
    $steps = array_map(fn ($run) => $this->steps($run)['pass'], $this->runs());
    expect(array_count_values(array_column($steps, 'outcome')))->toBe(['continue' => 3, 'skipped' => 1])
        ->and(collect($steps)->firstWhere('outcome', 'skipped')->details['reason'])->toBe('moves_limit');

    $notices = Notice::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('kind', 'conversation.rule_moves')->get();
    expect($notices->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->owner->id, $admin->id])->sort()->values()->all())
        ->and($notices[0]->title)->toContain('3 veces hoy')->and($notices[0]->body)->toContain('«Primera», «Segunda» y «Tercera»')->toContain('se queda con')->not->toContain('Cuarta');

    // Ni en la historia del chat ni en lo que ve quien lo abre: solo se cuenta.
    $shown = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('events');
    expect(collect($shown)->pluck('kind')->all())->not->toContain(RuleMoves::EVENT);
});

it('suma lo que pasa el tiempo máximo de respuesta, y al otro día vuelve a contar', function () {
    $chat = $this->waitingChat(0, ['assignee_id' => $this->ana->id]);
    $late = fn () => $this->inside(fn () => app(AssignConversation::class)->reassignLate($chat->refresh()));
    expect($late())->not->toBeNull()->and($late())->not->toBeNull();
    rmvPass($this, 'Nadie contesta', 10);
    $this->later(11);
    expect(rmvMoves($this, $chat))->toBe(3);

    $holder = $this->inside(fn () => $chat->refresh())->assignee_id;
    expect($late())->toBeNull()->and($this->inside(fn () => $chat->refresh())->assignee_id)->toBe($holder);
    $notice = Notice::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('kind', 'conversation.rule_moves')->where('user_id', $this->owner->id)->sole();
    expect($notice->body)->toContain('el tiempo máximo de respuesta y «Nadie contesta»');

    // En Colombia ya es jueves (en UTC lo es desde las 7 de la noche del miércoles).
    $this->travel(8)->hours();
    $this->later(0);
    expect($late())->toBeNull();
    $this->travel(6)->hours();
    $this->later(0);
    expect($late())->not->toBeNull();
});

it('darle dueño al que no tenía, o que lo mueva una persona, no cuenta', function () {
    $chat = $this->waitingChat();
    rmvPass($this, 'Nadie contesta', 10);
    $this->later(11);
    expect($this->inside(fn () => $chat->refresh())->assignee_id)->not->toBeNull()->and(rmvMoves($this, $chat))->toBe(0);
    foreach ([$this->ana, $this->luis, $this->marta, $this->ana, $this->luis] as $user) {
        $this->inside(fn () => app(AssignConversation::class)->assign($chat->refresh(), $user->id, $this->owner->id));
    }
    expect(rmvMoves($this, $chat))->toBe(0)
        ->and($this->inside(fn () => app(AssignConversation::class)->reassignLate($chat->refresh())))->not->toBeNull()->and(rmvMoves($this, $chat))->toBe(1);
});

it('con nadie más a quién pasárselo no se cuenta ni se avisa', function () {
    DB::table('workspace_user')->whereIn('user_id', [$this->luis->id, $this->marta->id])->delete();
    $chat = $this->waitingChat(0, ['assignee_id' => $this->ana->id]);
    foreach (range(1, 4) as $i) {
        expect($this->inside(fn () => app(AssignConversation::class)->reassignLate($chat->refresh())))->toBeNull();
    }
    expect(rmvMoves($this, $chat))->toBe(0)->and(Notice::withoutWorkspaceScope()->where('kind', 'conversation.rule_moves')->count())->toBe(0);
});
