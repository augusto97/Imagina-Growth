<?php

require_once __DIR__.'/../LeadsHelpers.php';

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * «¿Cómo te fue?» (0.92.0, docs/diseno/venta-en-el-chat.md §5): al terminar una llamada o una tarea, dos toques dicen cómo le fue y qué sigue. No obliga,
 * se apaga, y lo que sigue queda como una tarea para que no se pierda.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:17:00', 'America/Bogota')); // un miércoles
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    Http::fake();
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->task = fn (?Lead $lead, array $attrs = []) => leadsRun($this, fn () => LeadTask::query()->create($attrs + ['workspace_id' => $this->ws->id, 'lead_id' => $lead?->id, 'contact_id' => $lead?->contact_id,
        'owner_id' => $this->owner->id, 'kind' => 'call', 'title' => 'Llamar por la propuesta', 'due_at' => now(), 'status' => 'open', 'source' => 'user']));
    $this->ask = fn (string $what, $as = null) => $this->actingAs($as ?? $this->owner)->getJson("{$this->base}/leads/outcome?{$what}")->assertOk()->json('ask');
    $this->tell = fn (array $data, $as = null) => $this->actingAs($as ?? $this->owner)->postJson("{$this->base}/leads/outcome", $data);
    $this->local = fn (string $at) => CarbonImmutable::parse($at)->setTimezone('America/Bogota')->format('Y-m-d H:i');
    $this->call = function (Lead $lead, array $attrs = []): Call {
        return leadsRun($this, function () use ($lead, $attrs) {
            $wa = ChannelAccount::query()->firstOrCreate(['workspace_id' => $this->ws->id, 'external_id' => '1001'], ['channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]);
            $chat = Conversation::query()->firstOrCreate(['workspace_id' => $this->ws->id, 'contact_id' => $lead->contact_id, 'channel_account_id' => $wa->id], ['status' => 'open']);

            return Call::query()->create($attrs + ['workspace_id' => $this->ws->id, 'channel_account_id' => $wa->id, 'conversation_id' => $chat->id, 'contact_id' => $lead->contact_id, 'provider_call_id' => 'wacid.'.Str::random(10),
                'direction' => 'out', 'status' => 'completed', 'placed_by' => $this->owner->id, 'purpose' => 'sales', 'country' => 'CO', 'started_at' => now()->subMinutes(5), 'answered_at' => now()->subMinutes(4), 'ended_at' => now(),
                'duration_seconds' => 240]);
        });
    };
});

it('al terminar una llamada pregunta cómo le fue y qué sigue, y en dos toques queda', function () {
    $lead = leadsRow($this, ['last_activity_at' => now()->subDays(5)]);
    $task = ($this->task)($lead);
    $this->actingAs($this->owner)->patchJson("{$this->base}/leads/tasks/{$task->publicId()}", ['status' => 'done'])->assertOk();

    $ask = ($this->ask)('task='.$task->publicId());
    expect($ask)->toMatchArray(['key' => 'task:'.$task->publicId(), 'kind' => 'call', 'title' => 'Llamar por la propuesta', 'lead' => $lead->publicId(), 'outcome' => null, 'known' => false, 'misses' => 0])
        ->and($ask['person']['name'])->toBe('Ana Ruiz')
        ->and(($this->local)($ask['again']['no_answer']))->toBe('2026-12-24 10:15') // mañana a la misma hora, sin segundos raros
        ->and(($this->local)($ask['again']['will_tell']))->toBe('2026-12-26 10:15');

    ($this->tell)(['key' => $ask['key'], 'outcome' => 'no_answer'])->assertOk();
    $res = ($this->tell)(['key' => $ask['key'], 'outcome' => 'no_answer', 'next' => 'call'])->assertOk()->json();
    expect(($this->local)($res['next']['due_at']))->toBe('2026-12-24 10:15')->and($res['next']['title'])->toBe('Volver a llamar');

    $next = leadsRun($this, fn () => LeadTask::findByPublicId($res['next']['id']));
    expect($next->kind)->toBe('call')->and($next->status)->toBe('open')->and($next->lead_id)->toBe($lead->id)->and($next->owner_id)->toBe($this->owner->id)
        ->and(leadsRun($this, fn () => $task->fresh())->outcome)->toBe('no_answer');
    // Una sola línea en la historia, con lo último que se dijo.
    $lines = leadsActivities($this, $lead)->where('kind', 'outcome');
    expect($lines)->toHaveCount(1)->and($lines->first()->data)->toMatchArray(['task' => $task->publicId(), 'kind' => 'call', 'outcome' => 'no_answer', 'next' => 'call'])
        ->and($lines->first()->actor)->toBe($this->owner->id);
});

it('tocar dos veces no crea dos llamadas; se puede cambiar la hora y también arrepentirse', function () {
    $lead = leadsRow($this);
    $key = 'task:'.($this->task)($lead, ['status' => 'done', 'done_at' => now()])->publicId();
    $first = ($this->tell)(['key' => $key, 'outcome' => 'will_tell', 'next' => 'call'])->assertOk()->json('next');
    $again = ($this->tell)(['key' => $key, 'outcome' => 'will_tell', 'next' => 'call', 'at' => '2026-12-29T15:00:00-05:00'])->assertOk()->json('next');
    expect($again['id'])->toBe($first['id'])->and(($this->local)($again['due_at']))->toBe('2026-12-29 15:00')->and($again['title'])->toBe('Llamar para saber qué decidió')
        ->and(leadsRun($this, fn () => LeadTask::query()->where('status', 'open')->count()))->toBe(1);

    ($this->tell)(['key' => $key, 'outcome' => 'will_tell', 'next' => 'none'])->assertOk()->assertJsonPath('next', null);
    expect(leadsRun($this, fn () => LeadTask::query()->where('status', 'open')->count()))->toBe(0);
});

it('«mañana» no cae un domingo ni un festivo', function () {
    $lead = leadsRow($this);
    $task = ($this->task)($lead);
    // El sábado 26 el siguiente es domingo: queda para el lunes. El jueves 24, el siguiente es Navidad: queda para el sábado.
    $this->travelTo(CarbonImmutable::parse('2026-12-26 09:02:00', 'America/Bogota'));
    expect(($this->local)(($this->ask)('task='.$task->publicId())['again']['no_answer']))->toBe('2026-12-28 09:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-24 09:02:00', 'America/Bogota'));
    expect(($this->local)(($this->ask)('task='.$task->publicId())['again']['no_answer']))->toBe('2026-12-26 09:00');
});

it('con varias llamadas sin respuesta seguidas lo cuenta, para proponer escribirle', function () {
    $lead = leadsRow($this);
    foreach ([['no_answer', 6], ['answered', 5], ['no_answer', 3], ['no_answer', 2]] as [$outcome, $days]) {
        ($this->task)($lead, ['status' => 'done', 'done_at' => now()->subDays($days), 'outcome' => $outcome]);
    }
    ($this->task)(leadsRow($this), ['status' => 'done', 'done_at' => now(), 'outcome' => 'no_answer']); // de otra persona
    $task = ($this->task)($lead);
    expect(($this->ask)('task='.$task->publicId())['misses'])->toBe(2);
});

it('una llamada de WhatsApp hecha desde la app pregunta lo mismo, y si no contestaron ya se sabe', function () {
    $lead = leadsRow($this);
    $missed = ($this->call)($lead, ['status' => 'missed', 'answered_at' => null, 'duration_seconds' => null]);
    $ask = ($this->ask)('call='.$missed->publicId());
    expect($ask)->toMatchArray(['key' => 'call:'.$missed->publicId(), 'kind' => 'call', 'title' => null, 'outcome' => 'no_answer', 'known' => true, 'lead' => $lead->publicId()])
        ->and(leadsRun($this, fn () => LeadTask::query()->count()))->toBe(0); // preguntar no guarda nada

    ($this->tell)(['key' => $ask['key'], 'outcome' => 'no_answer'])->assertOk();
    ($this->tell)(['key' => $ask['key'], 'outcome' => 'no_answer', 'next' => 'call'])->assertOk();
    $done = leadsRun($this, fn () => LeadTask::query()->where('source', 'call')->sole());
    expect($done->status)->toBe('done')->and($done->outcome)->toBe('no_answer')->and($done->title)->toBe('Llamada de WhatsApp')->and($done->lead_id)->toBe($lead->id)
        ->and(($this->ask)('call='.($this->call)($lead)->publicId()))->toMatchArray(['outcome' => 'answered', 'known' => true, 'misses' => 1]);

    // Sin un lead abierto no hay qué seguir: no estorba.
    $lost = leadsRow($this, ['stage' => 'lost', 'lost_at' => now()]);
    expect(($this->ask)('call='.($this->call)($lost)->publicId()))->toBeNull();
    // Una que sigue en curso, tampoco.
    expect(($this->ask)('call='.($this->call)($lead, ['status' => 'answered', 'ended_at' => null])->publicId()))->toBeNull();
});

it('lo que se escribe en «otro» va cifrado y queda en la historia', function () {
    $lead = leadsRow($this);
    $task = ($this->task)($lead, ['status' => 'done', 'done_at' => now()]);
    ($this->tell)(['key' => 'task:'.$task->publicId(), 'outcome' => 'other', 'note' => 'Contestó la hija de Carlos'])->assertOk();
    $line = leadsActivities($this, $lead)->where('kind', 'outcome')->sole();
    expect(json_encode($line->data))->not->toContain('Carlos');
    $shown = collect($this->actingAs($this->owner)->getJson("{$this->base}/leads/{$lead->publicId()}")->assertOk()->json('activities'))->firstWhere('kind', 'outcome');
    expect($shown['data'])->toMatchArray(['outcome' => 'other', 'note' => 'Contestó la hija de Carlos']);
    ($this->tell)(['key' => 'task:'.$task->publicId(), 'outcome' => 'inventado'])->assertStatus(422);
});

it('se apaga para todo el negocio, y apagada no pregunta', function () {
    $lead = leadsRow($this);
    $task = ($this->task)($lead);
    $this->actingAs($this->owner)->getJson("{$this->base}/leads/settings")->assertOk()->assertJsonPath('ask_outcome', true);
    $this->putJson("{$this->base}/leads/settings", ['ask_outcome' => false])->assertOk()->assertJsonPath('ask_outcome', false);
    expect(($this->ask)('task='.$task->publicId()))->toBeNull()->and(($this->ask)('call='.($this->call)($lead)->publicId()))->toBeNull();
});

it('el rol agente solo dice cómo le fue en lo suyo', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $mine = leadsRow($this, ['owner_id' => $agent->id]);
    $task = ($this->task)($mine, ['owner_id' => $agent->id]);
    expect(($this->ask)('task='.$task->publicId(), $agent))->toMatchArray(['lead' => $mine->publicId()]);
    $other = ($this->task)(leadsRow($this));
    $this->actingAs($agent)->getJson("{$this->base}/leads/outcome?task={$other->publicId()}")->assertNotFound();
    ($this->tell)(['key' => 'task:'.$other->publicId(), 'outcome' => 'answered'], $agent)->assertNotFound();
    // La llamada de otra persona, tampoco.
    $call = ($this->call)(leadsRow($this));
    $this->actingAs($agent)->getJson("{$this->base}/leads/outcome?call={$call->publicId()}")->assertNotFound();
});
