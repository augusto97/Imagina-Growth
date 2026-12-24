<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Says\Jobs\DecideHeldChat;
use App\Domain\Inbox\Says\Jobs\ReadSaysJob;
use App\Domain\Inbox\Says\SaysRouting;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Inbox\Support\SaysFixtures;

uses(SaysFixtures::class);

/*
 * «Si el cliente dice…» en el reparto (0.93.0, docs/diseno/reglas-y-ritmo.md §3): el chat va a quien dice la regla sin hacer esperar a nadie. Si la
 * IA no contesta a tiempo, manda la regla de abajo; y un chat que ya se había repartido solo cambia de manos si nadie lo ha atendido.
 */

beforeEach(function () {
    $this->setUpSays();
    $this->sofia = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    foreach ([$this->sofia, $this->mateo] as $u) {
        app(InboxPresence::class)->heartbeat($this->ws->id, $u->id, true);
    }
});

/** Las reglas de reparto: la de la idea manda a Sofía y, si se pide, otra de abajo. */
function srtRules($test, array $rules): void
{
    $settings = (array) ($test->ws->refresh()->settings ?? []);
    $settings['inbox'] = ['auto_assign' => true, 'rules' => $rules, 'routing' => ['method' => 'round_robin', 'max_open' => null, 'sticky' => false, 'reopen_offline' => false]];
    $test->ws->forceFill(['settings' => $settings])->save();
}

function srtIdea($test, string $phrase, User $to, array $when = []): array
{
    return ['when' => $when + ['says' => $phrase], 'to' => ['user' => $to->publicId()]];
}

function srtRead($test, Message $message): void
{
    ($test->in)(fn () => app()->call([new ReadSaysJob($test->ws->id, (string) $message->conversation_id, $message->id), 'handle']));
}

function srtDecide($test, Conversation $chat): void
{
    ($test->in)(fn () => app()->call([new DecideHeldChat($test->ws->id, $chat->id), 'handle']));
}

/** @return list<array<string, mixed>> quién lo recibió, en orden */
function srtMoves($test, Conversation $chat): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'assigned')->orderBy('id')->get()->map(fn (ConversationEvent $e): array => (array) $e->data)->all());
}

it('el chat espera unos segundos sin asignar y va a quien dice la regla', function () {
    srtRules($this, [srtIdea($this, self::WHOLESALE, $this->sofia)]);
    Queue::fake();
    $chat = $this->chatWith();
    $message = $this->says($chat, 'Buenas, ¿manejan precio por docenas para revender?');

    expect($chat->refresh()->assignee_id)->toBeNull()->and(SaysRouting::held($chat))->toBeTrue();
    Queue::assertPushed(DecideHeldChat::class, 1);
    Queue::assertPushed(ReadSaysJob::class, 1);

    $this->aiHears('precio por docenas para revender');
    srtRead($this, $message);
    expect($chat->refresh()->assignee_id)->toBe($this->sofia->id)
        ->and(srtMoves($this, $chat))->toHaveCount(1)
        ->and(srtMoves($this, $chat)[0])->toMatchArray(['via' => 'rule', 'says' => self::WHOLESALE]);
    // El plazo llega tarde: ya se repartió.
    srtDecide($this, $chat);
    expect(srtMoves($this, $chat))->toHaveCount(1);
});

it('si no lo dijo, sigue la regla de abajo', function () {
    srtRules($this, [srtIdea($this, self::WHOLESALE, $this->sofia), ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->mateo->publicId()]]]);
    Queue::fake();
    $chat = $this->chatWith();
    $message = $this->says($chat, '¿Hasta qué hora abren hoy?');
    $this->ai->replyJson(['dice' => []]);
    srtRead($this, $message);

    expect($chat->refresh()->assignee_id)->toBe($this->mateo->id)->and(SaysRouting::held($chat))->toBeFalse();
});

it('si la IA no contesta a tiempo manda la regla de abajo, y lo que lea después mueve el chat si nadie lo atendió', function () {
    srtRules($this, [srtIdea($this, self::WHOLESALE, $this->sofia), ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->mateo->publicId()]]]);
    Queue::fake();
    $chat = $this->chatWith();
    $message = $this->says($chat, 'Quiero comprar para revender');
    srtDecide($this, $chat);
    expect($chat->refresh()->assignee_id)->toBe($this->mateo->id);

    $this->aiHears('comprar para revender');
    srtRead($this, $message);
    expect($chat->refresh()->assignee_id)->toBe($this->sofia->id)->and(srtMoves($this, $chat))->toHaveCount(2);
});

it('si algo falla justo al repartirlo, el chat no se queda sin nadie', function (string $who) {
    srtRules($this, [srtIdea($this, self::WHOLESALE, $this->sofia)]);
    Queue::fake();
    $chat = $this->chatWith();
    $message = $this->says($chat, 'Buenas, ¿manejan precio por docenas para revender?');
    $this->aiHears('precio por docenas para revender');
    $falls = true;
    Conversation::updating(function (Conversation $c) use (&$falls): void {
        if ($falls && $c->isDirty('assignee_id')) {
            $falls = false;
            throw new RuntimeException('Se cayó la base.');
        }
    });

    // Se cae quien lo iba a repartir (la lectura o el plazo): el otro, o el segundo intento, lo reparte.
    expect(fn () => $who === 'reading' ? srtRead($this, $message) : srtDecide($this, $chat))->toThrow(RuntimeException::class);
    expect($chat->refresh()->assignee_id)->toBeNull()->and(SaysRouting::held($chat))->toBeTrue();
    srtDecide($this, $chat);
    expect($chat->refresh()->assignee_id)->not->toBeNull()->and(SaysRouting::held($chat))->toBeFalse()
        ->and((new DecideHeldChat($this->ws->id, $chat->id))->tries)->toBeGreaterThan(1);
})->with(['la lectura' => 'reading', 'el plazo' => 'deadline']);

it('sin IA no se espera nada', function () {
    srtRules($this, [srtIdea($this, self::WHOLESALE, $this->sofia), ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->mateo->publicId()]]]);
    Queue::fake();
    $this->ai->enabled = false;
    $chat = $this->chatWith();
    $this->says($chat, 'Quiero comprar para revender');

    expect($chat->refresh()->assignee_id)->toBe($this->mateo->id)->and(SaysRouting::held($chat))->toBeFalse();
    Queue::assertNotPushed(DecideHeldChat::class);
});

it('no espera si otra regla de arriba ya lo toma, si no cumple lo demás o si solo saludó', function () {
    srtRules($this, [
        ['when' => ['label' => 'vip'], 'to' => ['user' => $this->mateo->publicId()]],
        srtIdea($this, self::WHOLESALE, $this->sofia, ['channel' => 'instagram']),
        srtIdea($this, self::REFUND, $this->sofia),
        ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->mateo->publicId()]],
    ]);
    Queue::fake();
    $vip = $this->chatWith('Rosa', ['labels' => ['vip']]);
    $this->says($vip, 'Quiero comprar para revender');
    $hello = $this->chatWith('Pedro');
    $this->says($hello, 'Hola, buenas tardes');

    expect($vip->refresh()->assignee_id)->toBe($this->mateo->id)->and($hello->refresh()->assignee_id)->toBe($this->mateo->id);
    Queue::assertNotPushed(DecideHeldChat::class);
});

it('el chat que empezó con un «hola» pasa a quien dice la regla solo si nadie lo ha atendido', function (?string $touch, bool $moves) {
    srtRules($this, [srtIdea($this, self::REFUND, $this->sofia), ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->mateo->publicId()]]]);
    Queue::fake();
    $chat = $this->chatWith();
    $this->says($chat, 'Hola');
    expect($chat->refresh()->assignee_id)->toBe($this->mateo->id);

    if ($touch === 'escribió') {
        $this->answers($chat, 'Hola, ¿en qué te ayudo?');
    } elseif ($touch !== null) {
        $this->actingAs($this->mateo)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/notes", ['body' => 'Ya lo reviso'])->assertSuccessful();
    }
    $this->travel(1)->minutes();
    $message = $this->says($chat, 'Llegó roto, devuélvanme la plata');
    expect($chat->refresh()->assignee_id)->toBe($this->mateo->id)->and(SaysRouting::held($chat))->toBeFalse(); // ya es de alguien: nadie espera
    $this->aiHears('devuélvanme la plata');
    srtRead($this, $message);

    expect($chat->refresh()->assignee_id)->toBe($moves ? $this->sofia->id : $this->mateo->id);
})->with([
    'nadie lo tocó' => [null, true],
    'Mateo ya le escribió' => ['escribió', false],
    'Mateo dejó una nota' => ['nota', false],
]);

it('mientras se decide, el aviso al celular espera para sonarle a quien le toca', function () {
    srtRules($this, [srtIdea($this, self::WHOLESALE, $this->sofia)]);
    Queue::fake();
    $chat = $this->chatWith();
    $this->says($chat, 'Quiero comprar para revender');
    Queue::assertPushed(PushInboundMessage::class, 1);
    ($this->in)(fn () => app()->call([new PushInboundMessage($this->ws->id, $chat->id), 'handle']));
    expect(Queue::pushed(PushInboundMessage::class))->toHaveCount(2); // vuelve en unos segundos
});

it('en Ajustes se escribe la idea, y dice qué le falta', function () {
    $save = fn (array $rules) => $this->actingAs($this->owner)->putJson("{$this->api}/inbox/settings", ['auto_assign' => true, 'rules' => $rules]);
    $rule = fn (string $phrase): array => srtIdea($this, $phrase, $this->sofia);

    $save([$rule('  Pregunta por ventas al por mayor. ')])->assertOk()->assertJsonPath('rules.0.when.says', 'Pregunta por ventas al por mayor');
    $save([$rule('queja')])->assertUnprocessable()->assertJsonValidationErrors(['rules.0.when.says' => 'idea completa']);
    $save([$rule('dice que está embarazada')])->assertUnprocessable()->assertJsonValidationErrors(['rules.0.when.says' => 'la salud de una persona']);
    $many = array_map(fn (int $i): array => $rule('pregunta por el producto número '.$i), range(1, 11));
    $save($many)->assertUnprocessable()->assertJsonValidationErrors(['rules' => '10']);
    $save(array_slice($many, 0, 10))->assertOk();
});
