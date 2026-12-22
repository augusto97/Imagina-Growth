<?php

use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatTaskFixtures.php';

/*
 * La base de las acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.3 y §10): una acción viva por chat,
 * lo que lleva va cifrado y el atajo de unas preguntas no se repite en el negocio.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open']));
});

it('la base no deja dos acciones vivas en el mismo chat; al terminar una, puede empezar otra', function () {
    $first = chatTaskRunning($this->ws, $this->chat);
    expect($first->publicId())->toStartWith('ctk_')->and($first->isRunning())->toBeTrue()
        ->and(fn () => chatTaskRunning($this->ws, $this->chat))->toThrow(UniqueConstraintViolationException::class);

    ($this->in)(fn () => $first->forceFill(['status' => 'done', 'end_reason' => 'booked', 'active_conversation_id' => null, 'ended_at' => now()])->save());
    chatTaskRunning($this->ws, $this->chat, ['kind' => 'questions', 'step' => 'q1']);
    expect(($this->in)(fn () => ChatTask::query()->where('conversation_id', $this->chat->id)->count()))->toBe(2);
});

it('lo que lleva la acción se guarda cifrado y no sale al convertir el modelo', function () {
    $task = chatTaskRunning($this->ws, $this->chat, ['data' => ['answers' => ['q1' => 'mitienda.com']], 'summary' => ['text' => 'Sitio: mitienda.com']]);
    $raw = DB::table('chat_tasks')->where('id', $task->id)->first();
    expect($raw->data)->not->toContain('mitienda')->and($raw->summary)->not->toContain('mitienda');
    $fresh = ($this->in)(fn () => ChatTask::query()->findOrFail($task->id));
    expect($fresh->data['answers']['q1'])->toBe('mitienda.com')->and($fresh->prior['ai_mode'])->toBe('auto')
        ->and($fresh->toArray())->not->toHaveKeys(['data', 'summary']);
});

it('cada estado final tiene sus motivos', function () {
    expect(array_keys(ChatTask::END_REASONS))->toBe(array_values(array_diff(ChatTask::STATUSES, ['running'])));
    foreach (array_merge(...array_values(ChatTask::END_REASONS)) as $reason) {
        expect(strlen($reason))->toBeLessThanOrEqual(24);
    }
});

it('el atajo de unas preguntas es único en el negocio', function () {
    $set = chatTaskQuestions($this->ws, ['shortcut' => 'datos-soporte']);
    expect($set->publicId())->toStartWith('qs_')->and($set->refresh()->active)->toBeTrue()
        ->and(array_diff(array_column($set->questions, 'type'), ChatQuestionSet::QUESTION_TYPES))->toBe([])
        ->and(fn () => chatTaskQuestions($this->ws, ['shortcut' => 'datos-soporte']))->toThrow(UniqueConstraintViolationException::class);
});
