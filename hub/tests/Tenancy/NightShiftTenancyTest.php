<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Home\Support\TimeSaved;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Mientras dormías» y el tiempo ahorrado (0.33.0, R10, hub/CLAUDE.md §4): lo que atendió la IA fuera de horario y lo
 * que tarda el equipo en responder son de cada espacio de trabajo, aunque las horas sean las mismas.
 */

beforeEach(function () {
    // Martes 15 de diciembre de 2026, 10:00 a. m. en Bogotá: la noche fue del lunes 18:00 al martes 8:00.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    foreach (['a' => [1, 60], 'b' => [3, 240]] as $k => [$turns, $seconds]) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        $account = app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]));
        $contact = app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']));
        $conversation = strtoupper((string) Str::ulid());
        DB::table('conversations')->insert(['id' => $conversation, 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'created_at' => '2026-12-01 15:00:00', 'updated_at' => '2026-12-01 15:00:00']);
        for ($i = 0; $i < $turns; $i++) {
            DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'conversation_id' => $conversation,
                'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'created_at' => '2026-12-15 07:00:00', 'updated_at' => '2026-12-15 07:00:00']);
        }
        // 20 respuestas del equipo, cada una a los `$seconds` del mensaje del cliente.
        for ($i = 0; $i < TimeSaved::MIN_SAMPLES; $i++) {
            $at = CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC')->addHours($i);
            foreach (['in' => $at, 'out' => $at->addSeconds($seconds)] as $direction => $when) {
                $id = strtoupper((string) Str::ulid());
                DB::table('messages')->insert(['id' => $id, 'workspace_id' => $ws->id, 'conversation_id' => $conversation, 'channel_account_id' => $account->id,
                    'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
                    'status' => $direction === 'in' ? 'received' : 'sent', 'created_at' => $when, 'updated_at' => $when]);
                if ($direction === 'out') {
                    DB::table('conversation_events')->insert(['workspace_id' => $ws->id, 'conversation_id' => $conversation, 'kind' => 'message',
                        'actor' => (string) $owner->id, 'data' => json_encode(['message' => 'msg_'.$id]), 'created_at' => $when]);
                }
            }
        }
        $this->{$k} = ['ws' => $ws, 'owner' => $owner];
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('lo de la noche y el ritmo del equipo solo cuentan lo de su espacio de trabajo', function () {
    foreach (['a' => [1, 1.0], 'b' => [3, 4.0]] as $k => [$turns, $pace]) {
        $ws = $this->{$k}['ws'];
        $night = app(CurrentWorkspace::class)->run($ws, fn () => app(HomeConversations::class)->night($ws));
        expect(TimeSaved::pace($ws->id))->toBe(['minutes' => $pace, 'measured' => true, 'samples' => TimeSaved::MIN_SAMPLES])
            ->and($night)->toMatchArray(['attended' => 1, 'resolved_alone' => 1, 'minutes_saved' => (int) round($turns * $pace)])
            ->and($this->actingAs($this->{$k}['owner'])->getJson("/api/w/{$ws->publicId()}/home/detail?metric=attended&period=night")->assertOk()->json('total'))->toBe(1);
    }
    // Con la sesión de un negocio no se abre la noche del otro.
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/home/detail?metric=attended&period=night")->assertNotFound();
});
