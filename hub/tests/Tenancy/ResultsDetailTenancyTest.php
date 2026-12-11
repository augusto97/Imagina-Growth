<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Abrir cada cifra de Resultados con sus fechas (0.33.0, R6, hub/CLAUDE.md §4): la hoja de un espacio de trabajo nunca
 * trae chats ni ventas de otro, aunque las fechas sean las mismas.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    foreach (['a' => 1, 'b' => 3] as $k => $n) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        $account = app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]));
        for ($i = 0; $i < $n; $i++) {
            $contact = app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']));
            $conversation = strtoupper((string) Str::ulid());
            DB::table('conversations')->insert(['id' => $conversation, 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'ai_mode' => 'auto', 'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-10 15:00:00']);
            foreach (['in', 'out'] as $direction) {
                DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'conversation_id' => $conversation,
                    'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
                    'status' => $direction === 'in' ? 'received' : 'sent', 'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-10 15:00:00']);
            }
            DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'stage' => 'won',
                'origin' => 'whatsapp', 'value_ws' => 10000, 'won_at' => '2026-12-11 15:00:00', 'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-11 15:00:00']);
        }
        $this->{$k} = ['ws' => $ws, 'owner' => $owner];
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('la hoja de cada cifra con fechas solo trae lo de su espacio de trabajo', function () {
    $sheet = fn (array $t, string $metric) => $this->actingAs($t['owner'])
        ->getJson("/api/w/{$t['ws']->publicId()}/home/detail?metric={$metric}&period=range&from=2026-12-01&to=2026-12-14")->assertOk()->json();

    foreach (['a' => 1, 'b' => 3] as $k => $n) {
        expect($sheet($this->{$k}, 'chats')['total'])->toBe($n)
            ->and($sheet($this->{$k}, 'replied')['total'])->toBe($n)
            ->and($sheet($this->{$k}, 'conversation_sales')['total'])->toBe($n)
            ->and(collect($sheet($this->{$k}, 'lead_sales')['rows'])->sum(fn ($r) => (float) $r['amount']))->toEqual(10000.0 * $n);
    }
    // Con la sesión de un negocio no se abre el otro.
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/home/detail?metric=chats&period=range&from=2026-12-01&to=2026-12-14")->assertNotFound();
});
