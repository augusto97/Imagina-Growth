<?php

use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Chats, leads y citas en «Pregúntale a tus datos» (R8, hub/CLAUDE.md §4): lo de un espacio de trabajo nunca suma en otro.
 */

beforeEach(function () {
    config(['igr.analytics.cache' => false]);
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
            DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'conversation_id' => $conversation, 'channel_account_id' => $account->id,
                'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered',
                'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-10 15:00:00']);
            DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'stage' => 'won',
                'origin' => 'whatsapp', 'value_ws' => 10000, 'won_at' => '2026-12-11 15:00:00', 'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-11 15:00:00']);
            DB::table('appointments')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $contact->id,
                'service_id' => strtoupper((string) Str::ulid()), 'starts_at' => '2026-12-12 15:00:00', 'ends_at' => '2026-12-12 16:00:00', 'status' => 'completed',
                'created_at' => '2026-12-10 15:00:00', 'updated_at' => '2026-12-12 16:00:00']);
        }
        $this->{$k} = $ws;
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo cuenta solo sus chats, sus leads, sus citas y lo vendido desde sus chats', function () {
    $metrics = ['chats', 'chat_sales', 'leads_won', 'appointments_completed'];
    $period = Period::make('America/Bogota', '2026-12-01', '2026-12-14', 'none');
    $run = fn ($ws) => app(CurrentWorkspace::class)->run($ws, fn () => app(MetricQueryRunner::class)->run($ws, new MetricQuery($metrics, [], $period, new Filters))['totals']);

    expect($run($this->a))->toBe(['chats' => 1, 'chat_sales' => 10000.0, 'leads_won' => 1, 'appointments_completed' => 1])
        ->and($run($this->b))->toBe(['chats' => 3, 'chat_sales' => 30000.0, 'leads_won' => 3, 'appointments_completed' => 3]);
});
