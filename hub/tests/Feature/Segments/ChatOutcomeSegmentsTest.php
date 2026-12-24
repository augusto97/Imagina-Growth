<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Segments\Support\PendingSegmentEvaluation;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * «Cómo terminó su último chat» (0.88.0, docs/diseno/equipo-en-orden.md §4): los de «Muy caro» para una oferta. Vale el último chat que se
 * le cerró, en cualquier número; uno archivado sigue sirviendo y se recalcula apenas se cierra un chat.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp', 'messenger']);
    $this->accounts = DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->pluck('id', 'channel')->all();
    $this->base = "/api/w/{$this->ws->publicId()}/segments";
});

function cosContact($test, string $name): Contact
{
    return $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'phone' => '+57300'.random_int(1000000, 9999999)]));
}

function cosChat($test, Contact $contact, ?string $outcome, ?CarbonImmutable $closed, string $channel = 'whatsapp', string $status = 'closed'): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->accounts[$channel], 'status' => $status, 'ai_mode' => 'off',
        'outcome' => $outcome, 'outcome_at' => $closed, 'outcome_by' => $closed !== null ? $test->owner->id : null, 'last_inbound_at' => $closed ?? now(), 'created_at' => $closed ?? now(), 'updated_at' => $closed ?? now()]);

    return $id;
}

function cosPreview($test, array $condition): TestResponse
{
    return $test->actingAs($test->owner)->postJson($test->base.'/preview', ['definition' => ['op' => 'and', 'conditions' => [['type' => 'chat', 'field' => 'outcome'] + $condition]]]);
}

it('encuentra a quienes terminaron así su último chat, en cualquier número', function () {
    $now = CarbonImmutable::now();
    cosChat($this, cosContact($this, 'Caro'), 'expensive', $now->subDays(5));
    // Le pareció caro y después compró por otro número: ya no es de «Muy caro».
    $back = cosContact($this, 'Volvió');
    cosChat($this, $back, 'expensive', $now->subDays(9));
    cosChat($this, $back, 'sold', $now->subDays(2), 'messenger');
    // Terminó en «Muy caro» y volvió a escribir: sigue siendo cómo terminó la última vez.
    cosChat($this, cosContact($this, 'Escribe'), 'expensive', $now->subDays(40), status: 'open');
    cosChat($this, cosContact($this, 'Sin decir'), null, $now->subDays(5));
    cosContact($this, 'Sin chats');
    $count = fn (array $c): int => (int) cosPreview($this, $c)->assertOk()->json('count');

    expect($count(['operator' => 'in', 'value' => ['expensive']]))->toBe(2)
        ->and($count(['operator' => 'in', 'value' => ['expensive', 'sold']]))->toBe(3)
        ->and($count(['operator' => 'in', 'value' => ['expensive'], 'window' => ['kind' => 'last_days', 'days' => 30]]))->toBe(1)
        ->and($count(['operator' => 'not_in', 'value' => ['expensive']]))->toBe($count(['operator' => 'not_in', 'value' => ['sold']]) - 1);
});

it('se ofrece la lista del negocio con los archivados, y un grupo hecho con uno archivado sigue sirviendo', function () {
    $api = "/api/w/{$this->ws->publicId()}/inbox/outcomes";
    $this->actingAs($this->owner)->putJson($api, ['mode' => 'ask', 'outcomes' => [['key' => 'sold'], ['key' => 'quoted', 'name' => 'Con cotización']]])->assertOk();
    $options = $this->actingAs($this->owner)->getJson($this->base.'/options')->assertOk()->json();
    expect(collect($options['chat_fields'])->firstWhere('key', 'outcome')['operators'])->toBe(['in', 'not_in'])
        ->and(array_slice($options['chat_outcomes'], 0, 3))->toBe([['id' => 'sold', 'name' => 'Vendido', 'archived' => false], ['id' => 'quoted', 'name' => 'Con cotización', 'archived' => false], ['id' => 'resolved', 'name' => 'Resuelto', 'archived' => true]]);
    cosPreview($this, ['operator' => 'in', 'value' => ['expensive']])->assertOk();
    // Uno que ya no existe se quita; si no queda ninguno, se dice.
    cosPreview($this, ['operator' => 'in', 'value' => ['expensive', 'inventado']])->assertOk();
    expect(json_encode(cosPreview($this, ['operator' => 'in', 'value' => ['inventado']])->assertStatus(422)->json(), JSON_UNESCAPED_UNICODE))->toContain('Elige al menos un resultado.');
});

it('cerrar un chat, corregir su resultado o deshacerlo recalcula el grupo de esa persona', function () {
    $contact = cosContact($this, 'Caro');
    $chat = cosChat($this, $contact, null, null, status: 'open');
    $this->actingAs($this->owner)->postJson($this->base, ['name' => 'Les pareció caro', 'definition' => ['op' => 'and', 'conditions' => [['type' => 'chat', 'field' => 'outcome', 'operator' => 'in', 'value' => ['expensive']]]]])->assertCreated();
    $this->inWs(function () use ($contact, $chat) {
        DB::table('segments')->where('workspace_id', $this->ws->id)->update(['last_computed_at' => now()]);
        DependencyIndex::forget($this->ws->id);
        Queue::fake([EvaluateContactSegmentsJob::class]);
        $take = fn (): bool => PendingSegmentEvaluation::take($this->ws->id, $contact->id) !== [];
        $update = app(UpdateConversation::class);
        $c = Conversation::query()->findOrFail($chat);
        $update->status($c, 'closed', $this->owner->id, outcome: 'expensive');
        expect($take())->toBeTrue();
        $update->outcome($c, 'sold', $this->owner->id);
        expect($take())->toBeTrue();
        // Reabrir no cambia cómo terminó: no hay nada que recalcular.
        $update->status($c, 'open', $this->owner->id);
        expect($take())->toBeFalse();
    });
    // Cerrarlo desde la lista, con otros, y deshacerlo también (0.88.0): el «Deshacer» escribe en el chat sin pasar por el modelo.
    $w = "/api/w/{$this->ws->publicId()}/inbox";
    $pending = fn (): bool => $this->inWs(fn () => PendingSegmentEvaluation::take($this->ws->id, $contact->id) !== []);
    $token = $this->actingAs($this->owner)->postJson("{$w}/bulk", ['action' => 'close', 'outcome' => 'expensive', 'conversations' => [PrefixedId::encode(Conversation::ID_PREFIX, $chat)]])
        ->assertOk()->assertJsonPath('done', 1)->json('undo');
    expect($pending())->toBeTrue();
    $this->postJson("{$w}/bulk/undo", ['token' => $token])->assertOk()->assertJsonPath('undone', 1);
    expect($pending())->toBeTrue()->and(DB::table('conversations')->where('id', $chat)->value('outcome'))->toBe('sold');
});
