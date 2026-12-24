<?php

use App\Domain\Inbox\Jobs\SendToNextChat;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Inbox\Support\IncidentFixtures;

uses(IncidentFixtures::class);

/*
 * «Responderles a todos» los que escriben por lo mismo (0.93.0, docs/diseno/reglas-y-ritmo.md §4): un mensaje escrito en el momento, por la misma
 * barra y con las mismas reglas de una respuesta rápida a varios chats (0.88.0). También a quien solo le contestó la IA: lo que espera es la solución.
 */

beforeEach(function () {
    $this->setUpSays();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:52:00', 'America/Bogota'));
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->out = fn (): array => Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), 'graph.test'))->map(fn (array $pair): string => (string) ($pair[0]['text']['body'] ?? ''))->values()->all();
    $this->aiNames('el cupón NAVIDAD no funciona');
    $this->chats = $this->peopleSay(10, self::COUPON);
    $this->review();
    $this->incident = $this->incidents()[0];
    $this->to = fn (string $path, array $with = [], $who = null) => $this->actingAs($who ?? $this->owner)->postJson("{$this->api}/inbox/bulk-sends{$path}", $with + ['incident' => $this->incident->publicId(), 'text' => 'Ya lo arreglamos, {{ contacto.nombre }}.']);
    $this->set = fn (int $i, array $with) => DB::table('conversations')->where('id', $this->chats[$i]->id)->update($with);
});

it('les llega a todos los que esperan, también a quien solo le contestó la IA; con sus motivos, a quien no', function () {
    // La IA ya les dijo algo a dos; a otro ya le escribió Laura; uno está cerrado, otro bloqueado y otro escribió hace dos días.
    foreach ([0, 1] as $i) {
        $this->writeAt($this->chats[$i], 'Revisa que esté bien escrito', now(), 'out', ['idempotency_key' => 'agent:x'.$i]);
        ($this->set)($i, ['awaiting_since' => null, 'last_outbound_at' => now()]);
    }
    $this->writeAt($this->chats[2], 'Hola, ya lo miro', now(), 'out');
    ($this->set)(2, ['awaiting_since' => null, 'last_outbound_at' => now()]);
    ($this->set)(3, ['status' => 'closed']);
    DB::table('conversations')->where('id', $this->chats[4]->id)->update(['blocked_at' => now(), 'blocked_scope' => 'inbox']);
    ($this->set)(5, ['last_inbound_at' => now()->subHours(50), 'window_expires_at' => now()->subHours(26)]);

    $seen = ($this->to)('/preview')->assertOk();
    expect($seen->json('to'))->toBe(6)->and($seen->json('total'))->toBe(10)->and($seen->json('first.text'))->toMatch('/^Ya lo arreglamos, Persona \d\.$/')
        ->and(collect($seen->json('skipped'))->pluck('count', 'reason')->all())->toEqualCanonicalizing(['window' => 1, 'answered' => 1, 'closed' => 1, 'blocked' => 1]);

    $key = (string) Str::uuid();
    $made = ($this->to)('', ['key' => $key, 'version' => $seen->json('version')])->assertCreated();
    ($this->to)('', ['key' => $key])->assertOk();
    expect($made->json('send.title'))->toBe('el cupón NAVIDAD no funciona')->and(($this->out)())->toHaveCount(6)->toContain('Ya lo arreglamos, Persona 0.')
        ->and(($this->in)(fn () => BulkSend::query()->sole()->status))->toBe('done');

    // A los que ya les escribió una persona no se les repite; si alguno vuelve a escribir por eso, espera otra vez.
    $this->travel(2)->minutes();
    ($this->to)('/preview')->assertJsonPath('to', 0);
    ($this->to)('', ['key' => (string) Str::uuid()])->assertStatus(422);
    $this->writeAt($this->chats[0], 'sigue sin funcionar el cupón', now()->subSeconds(5));
    $this->review();
    ($this->to)('/preview')->assertJsonPath('to', 1);
});

it('quien solo atiende les responde a los suyos', function () {
    ($this->set)(0, ['assignee_id' => $this->laura->id]);
    ($this->set)(1, ['assignee_id' => $this->laura->id]);
    foreach (range(2, 9) as $i) {
        ($this->set)($i, ['assignee_id' => $this->owner->id]);
    }
    ($this->to)('/preview', [], $this->laura)->assertOk()->assertJsonPath('to', 2)->assertJsonPath('total', 2);
    ($this->to)('', ['key' => (string) Str::uuid()], $this->laura)->assertCreated();
    expect(($this->out)())->toHaveCount(2);
    $mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->to)('/preview', [], $mateo)->assertStatus(422)->assertJsonValidationErrors(['incident' => 'No tienes ninguno de esos chats']);
});

it('si otra persona toma un chat mientras sale, ese no se toca', function () {
    ($this->set)(0, ['assignee_id' => $this->laura->id]);
    ($this->to)('/preview')->assertJsonPath('to', 10); // quien administra los ve todos y sabe de quién es cada uno
    Queue::fake([SendToNextChat::class]);
    ($this->to)('', ['key' => (string) Str::uuid()])->assertCreated();
    ($this->set)(5, ['assignee_id' => $this->laura->id]);
    // Cada trabajo deja en la cola el del chat que sigue.
    for ($ran = 0; $ran < Queue::pushed(SendToNextChat::class)->count() && $ran < 20; $ran++) {
        ($this->in)(fn () => app()->call([Queue::pushed(SendToNextChat::class)[$ran], 'handle']));
    }
    $sent = ($this->in)(fn () => BulkSend::query()->sole());
    expect($sent->status)->toBe('done')->and($sent->items[$this->chats[5]->id]['reason'] ?? null)->toBe('taken')->and(($this->out)())->toHaveCount(9)->not->toContain('Ya lo arreglamos, Persona 5.');
});

it('un mensaje escrito en el momento solo sirve para un problema de muchos', function () {
    $ids = array_map(fn (Conversation $c): string => $c->publicId(), $this->chats);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/bulk-sends", ['text' => 'Promoción', 'conversations' => $ids, 'key' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('quick_reply_id');
    ($this->to)('/preview', ['text' => ''])->assertStatus(422)->assertJsonValidationErrors(['text' => 'Escribe qué les quieres decir']);
    ($this->to)('/preview', ['text' => str_repeat('a', 1001)])->assertStatus(422)->assertJsonValidationErrors(['text' => 'más corto']);
    ($this->to)('/preview', ['incident' => 'inc_01MAGDEGZHEAYB05STAT3AYBCG'])->assertNotFound();
    expect(($this->out)())->toBe([]);
});
