<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Queries\AdChatsReport;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MeasurementFixtures;

/*
 * Del anuncio al chat y a la venta (R4, hub/CLAUDE.md §4): los chats, el gasto y las ventas de un espacio de trabajo
 * nunca suman en otro, aunque compartan el ID del anuncio o de la campaña.
 */

uses(MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    foreach (['a' => 300000, 'b' => 999000] as $k => $amount) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        $this->coveredMeta($ws);
        [$account, $contact] = app(CurrentWorkspace::class)->run($ws, fn () => [
            ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]),
            Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']),
        ]);
        // El mismo anuncio y la misma campaña en los dos espacios de trabajo, a propósito.
        DB::table('ad_chat_arrivals')->insert(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => 'CV'.$k,
            'message_id' => strtoupper((string) Str::ulid()), 'channel' => 'whatsapp', 'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => 'AD1',
            'has_click_id' => true, 'arrived_at' => '2026-12-10 14:00:00']);
        DB::table('ad_spend_daily')->insert(['workspace_id' => $ws->id, 'platform' => 'meta', 'date' => '2026-12-10', 'campaign_id' => 'C1',
            'campaign_name' => "Navidad {$k}", 'adset_id' => 'S', 'ad_id' => 'AD1', 'ad_name' => "Video {$k}", 'spend' => $amount / 3, 'currency' => 'COP',
            'impressions' => 1, 'clicks' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $msg = strtoupper((string) Str::ulid());
        DB::table('messages')->insert(['id' => $msg, 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
            'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered',
            'sent_at' => '2026-12-11 15:00:00', 'created_at' => '2026-12-11 15:00:00', 'updated_at' => '2026-12-11 15:00:00']);
        DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999),
            'contact_id' => $contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => '2026-12-11 16:00:00', 'currency' => 'COP',
            'total' => $amount, 'total_ws' => $amount, 'attributed_message_id' => $msg, 'created_at' => '2026-12-11 16:00:00', 'updated_at' => now()]);
        $this->{$k} = (object) compact('owner', 'ws', 'contact');
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo ve solo sus chats, su gasto y sus ventas de anuncios', function () {
    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/measurement/ad-chats")->assertOk();
    expect($a->json('totals'))->toBe(['spend' => '100000.00', 'chats' => 1, 'sales' => ['revenue' => '300000.00', 'orders' => 1], 'return' => 3])
        ->and($a->json('campaigns.0.name'))->toBe('Navidad a')
        ->and($a->json('campaigns.0.ads.0.name'))->toBe('Video a');

    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/measurement/ad-chats")->assertOk();
    expect($b->json('totals'))->toBe(['spend' => '333000.00', 'chats' => 1, 'sales' => ['revenue' => '999000.00', 'orders' => 1], 'return' => 3])
        ->and($b->json('campaigns.0.name'))->toBe('Navidad b');

    // Nadie de B abre lo de A.
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/measurement/ad-chats")->assertNotFound();
});

it('la consulta con el espacio de trabajo de B no lee los chats de A aunque esté dentro del contexto de A', function () {
    $to = CarbonImmutable::parse('2026-12-16 00:00:00', 'America/Bogota');
    $report = app(CurrentWorkspace::class)->run($this->a->ws, fn () => app(AdChatsReport::class)->handle($this->b->ws, $to->subDays(30), $to));

    expect($report['totals']['sales']['revenue'])->not->toBe('300000.00')
        ->and($report['campaigns'][0]['name'] ?? null)->not->toBe('Navidad a');
});
