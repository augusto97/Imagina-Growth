<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Actions\ExpireTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agent\Support\TeamQuestionFixtures;

/*
 * Lo que se le preguntó al equipo cuando a la persona la unen con otra, la borran o pide sus datos (0.87.0,
 * docs/diseno/agente-pregunta-equipo.md §2): la respuesta sigue a la persona y, si la borran, no queda nada ni se escribe a nadie.
 */
uses(TeamQuestionFixtures::class);

beforeEach(function () {
    $this->setUpTeamQuestions();
    FakeAiGateway::install()->callTool('ask_team', $this->ask(about: 'Quiere el tenis blanco.'))->reply('Déjame confirmarlo con el equipo y te cuento por aquí.');
    $this->says('¿Tienen talla 38 en la sede norte?');
    $this->tell = fn (string $id) => ($this->in)(fn () => (new TellTeamAnswer($this->ws->id, $id))->handle(app(SalesAgent::class)));
});

it('si unen el chat con otro mientras se espera, la respuesta sale por el que queda', function () {
    $q = $this->question();
    $asked = $this->chat();
    // La misma persona tenía otro chat en ese número, más nuevo: ese es el que queda.
    $other = ($this->in)(function () use ($asked) {
        $twin = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana María', 'country' => 'CO', 'phone' => '+573001234567']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $twin->id, 'channel_account_id' => $asked->channel_account_id, 'status' => 'open', 'ai_mode' => 'auto',
            'opened_at' => now(), 'last_inbound_at' => now()->addMinute(), 'last_message_at' => now()->addMinute(), 'window_expires_at' => now()->addHours(20)]);
    });
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí, quedan dos pares')->assertOk();
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact->fresh(), Contact::query()->findOrFail($other->contact_id), 'manual', $this->owner->id));

    $q = $this->question();
    expect($q->conversation_id)->toBe($other->id)->and($q->contact_id)->toBe($this->contact->id)->and(($this->in)(fn () => Conversation::query()->find($asked->id)))->toBeNull();
    FakeAiGateway::install()->reply('Sí, en la sede norte quedan dos pares en talla 38.');
    ($this->tell)($q->id);
    expect(last($this->received()))->toBe('Sí, en la sede norte quedan dos pares en talla 38.')->and($this->question()->outcome)->toBe('told');
});

it('al borrar a la persona se va la pregunta: ni la respuesta ni el plazo le escriben a nadie', function () {
    $q = $this->question();
    Queue::fake([TellTeamAnswer::class]);
    $this->answer($q, 'Sí, quedan dos pares')->assertOk();
    $copy = $q->replicate()->forceFill(['id' => $q->id]);
    $cnv = $this->chat()->publicId();

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['ai_team_questions'])->toHaveCount(1)
        ->and($export['ai_team_questions'][0])->toMatchArray(['question' => '¿Hay talla 38 en la sede norte?', 'context' => 'Quiere el tenis blanco.', 'answer' => 'Sí, quedan dos pares']);

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect($counts['ai_team_questions'])->toBe(1)->and(DB::table('ai_team_questions')->count())->toBe(0);

    $sent = count($this->received());
    $ai = FakeAiGateway::install();
    ($this->tell)($q->id);
    expect(($this->in)(fn () => app(ExpireTeamQuestion::class)->handle($copy)))->toBe('skipped');
    Artisan::call('igr:agent:team-questions');
    expect($this->received())->toHaveCount($sent)->and($ai->requests)->toBe([]);
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$cnv}/ai-question/{$q->publicId()}/answer", ['answer' => 'Sí'])->assertNotFound();
});

it('las preguntas viejas se borran con los demás textos del agente', function () {
    DB::table('ai_team_questions')->update(['created_at' => now()->subDays(181), 'status' => 'expired']);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0);
});
