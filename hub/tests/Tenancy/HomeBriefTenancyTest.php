<?php

declare(strict_types=1);

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Para hoy» y sus arreglos (0.89.0, hub/CLAUDE.md §4): lo de un negocio nunca se ve, se prepara, se aprueba ni se deshace desde otro, ni
 * con la clave o el grupo del otro; lo que cada persona ya vio es de cada negocio.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $made = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k): array {
            ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'email', 'provider' => 'ses', 'display_name' => 'Correo', 'status' => 'active', 'is_default' => true]);
            ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'demo', 'display_name' => 'WhatsApp', 'status' => 'active', 'is_default' => true]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Persona {$k}", 'country' => 'CO',
                'email' => "persona-{$k}@ejemplo.com", 'email_bidx' => BlindIndex::email($ws->id, "persona-{$k}@ejemplo.com")]);
            $segment = Segment::query()->where('system_key', 'rfm_at_risk')->sole();
            $segment->forceFill(['name' => "Grupo {$k}", 'member_count' => 1])->save();
            DB::table('segment_memberships')->insert(['segment_id' => $segment->id, 'contact_id' => $contact->id, 'workspace_id' => $ws->id, 'entered_at' => now()]);
            DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => 'granted',
                'source' => 'checkout', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $insight = Insight::query()->create(['workspace_id' => $ws->id, 'detector_key' => 'valuable_at_risk', 'severity' => 'opportunity', 'title' => "Valiosos {$k}", 'facts' => ['customers' => 1], 'status' => 'new',
                'fingerprint' => 'f'.$k, 'recommended_action' => ['kind' => 'create_campaign', 'payload' => ['system_key' => 'rfm_at_risk', 'name' => "Campaña {$k}"]]]);
            $question = AgentQuestion::query()->create(['workspace_id' => $ws->id, 'question' => "¿Pregunta de {$k}?", 'kind' => 'unknown', 'target' => 'faq', 'origin' => 'unanswered', 'question_hash' => sha1($k), 'status' => 'pending', 'asks' => 1]);

            return compact('segment', 'insight', 'question');
        });
        $this->{$k} = (object) (compact('owner', 'ws') + $made);
    }
    $this->post = fn (object $who, object $where, string $key, string $what, array $body = []) => $this->actingAs($who->owner)->postJson("/api/w/{$where->ws->publicId()}/home/brief/{$key}/{$what}", $body);
});

it('quien no es del negocio no llega a su lista ni a sus arreglos', function () {
    $key = 'insight:'.$this->b->insight->publicId();
    $this->actingAs($this->a->owner)->getJson("/api/w/{$this->b->ws->publicId()}/home/brief")->assertNotFound();
    $this->actingAs($this->a->owner)->postJson("/api/w/{$this->b->ws->publicId()}/home/brief/seen", ['keys' => [$key]])->assertNotFound();
    foreach (['prepare', 'apply', 'undo'] as $what) {
        ($this->post)($this->a, $this->b, $key, $what, ['mode' => 'approve', 'seen' => []])->assertNotFound();
    }
});

it('con la clave de otro negocio no se ve, no se aprueba y no se deshace nada', function () {
    $key = 'insight:'.$this->b->insight->publicId();
    ($this->post)($this->a, $this->a, $key, 'prepare')->assertOk()->assertExactJson(['gone' => true, 'done' => null]);
    ($this->post)($this->a, $this->a, $key, 'apply', ['mode' => 'approve', 'seen' => []])->assertOk()->assertJson(['gone' => true]);

    // B la aprueba; desde A no se ve cómo quedó ni se deshace.
    $seen = ($this->post)($this->b, $this->b, $key, 'prepare')->assertOk()->json('sheet.seen');
    ($this->post)($this->b, $this->b, $key, 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk()->assertJsonPath('result.status', 'done');
    ($this->post)($this->a, $this->a, $key, 'prepare')->assertOk()->assertExactJson(['gone' => true, 'done' => null]);
    ($this->post)($this->a, $this->a, $key, 'undo')->assertUnprocessable();
    expect(DB::table('campaigns')->where('workspace_id', $this->a->ws->id)->count())->toBe(0)->and(DB::table('campaigns')->where('workspace_id', $this->b->ws->id)->value('status'))->toBe(Campaign::SCHEDULED);
});

it('la misma clave en dos negocios son dos arreglos: cada uno con lo suyo', function () {
    $a = ($this->post)($this->a, $this->a, 'agent_questions', 'prepare')->assertOk()->json('sheet');
    expect($a['question']['question'])->toBe('¿Pregunta de a?');
    ($this->post)($this->a, $this->a, 'agent_questions', 'apply', ['mode' => 'approve', 'input' => ['answer' => 'Respuesta de a.'], 'seen' => $a['seen']])->assertOk()->assertJsonPath('result.status', 'done');

    $b = ($this->post)($this->b, $this->b, 'agent_questions', 'prepare')->assertOk()->json('sheet');
    expect($b['question']['question'])->toBe('¿Pregunta de b?');
    // Con lo que vio A no se contesta la de B.
    ($this->post)($this->b, $this->b, 'agent_questions', 'apply', ['mode' => 'approve', 'input' => ['answer' => 'Otra.'], 'seen' => $a['seen']])->assertOk()->assertJsonPath('changed', true);
    expect(DB::table('knowledge_sources')->where('workspace_id', $this->b->ws->id)->count())->toBe(0)
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => HomeBriefFix::query()->count()))->toBe(0);
});

it('lo que una persona ya vio y lo que le dejó a quien administra es de cada negocio', function () {
    // La misma persona en los dos negocios.
    $this->b->ws->users()->attach($this->a->owner->id, ['role' => WorkspaceRole::Owner->value]);
    $this->actingAs($this->a->owner)->postJson("/api/w/{$this->a->ws->publicId()}/home/brief/seen", ['keys' => ['agent_questions']])->assertNoContent();
    $seen = fn (object $w) => collect($this->actingAs($this->a->owner)->getJson("/api/w/{$w->ws->publicId()}/home/brief")->assertOk()->json())->flatten(1)->firstWhere('key', 'agent_questions')['seen'];
    expect($seen($this->a))->toBeTrue()->and($seen($this->b))->toBeFalse();
});
