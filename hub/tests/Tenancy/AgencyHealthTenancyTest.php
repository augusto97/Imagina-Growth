<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * La salud por conversaciones del panel de agencia (0.31.0, A4) no se cruza entre clientes ni entre agencias: cada
 * cliente cuenta solo sus chats (con sus propios tipos de contacto) y su WhatsApp, y una agencia nunca ve los de otra.
 */

beforeEach(function () {
    FakeAiGateway::install();
    $this->w = AgencyWorld::make($this);
});

function agnTenancyChat(Workspace $ws, string $account, int $minutes, array $contact = []): void
{
    $person = app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create($contact + ['workspace_id' => $ws->id, 'first_name' => 'Cliente',
        'phone' => '+57302'.random_int(1000000, 9999999)]));
    DB::table('conversations')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $person->id,
        'channel_account_id' => $account, 'status' => 'open', 'ai_mode' => 'off', 'last_inbound_at' => now()->subMinutes($minutes),
        'awaiting_since' => now()->subMinutes($minutes), 'created_at' => now(), 'updated_at' => now()]);
}

function agnTenancyAccount(Workspace $ws, string $status): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('channel_accounts')->insert(['id' => $id, 'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WhatsApp', 'status' => $status, 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

it('cada cliente cuenta solo sus chats y su WhatsApp, y la agencia nunca ve los clientes de otra', function () {
    $w = $this->w;
    $waA = agnTenancyAccount($w->a, 'active');
    agnTenancyChat($w->a, $waA, 30);
    agnTenancyChat($w->a, $waA, 90);
    agnTenancyChat($w->a, $waA, 600, ['relationship' => 'personal']);                     // familia o amigos: no espera como cliente
    agnTenancyAccount($w->b, 'active');
    // El cliente de la otra agencia: WhatsApp caído y chats esperando desde hace días.
    $waC = agnTenancyAccount($w->c, 'disconnected');
    agnTenancyChat($w->c, $waC, 3000);
    agnTenancyChat($w->c, $waC, 4000);

    $mine = $this->actingAs($w->member)->getJson($w->api($w->b, 'agency/overview'))->assertOk()->json();
    $clients = collect($mine['clients'])->keyBy('id');
    expect($clients->keys()->all())->toEqualCanonicalizing([$w->a->publicId(), $w->b->publicId()])
        ->and($clients[$w->a->publicId()]['conversations']['waiting']['count'])->toBe(2)
        ->and($clients[$w->a->publicId()]['conversations']['waiting']['minutes'])->toBe(90)
        ->and($clients[$w->b->publicId()]['conversations']['waiting']['count'])->toBe(0)
        ->and($clients[$w->b->publicId()]['conversations']['whatsapp']['accounts'])->toBe(1)
        ->and($mine['totals']['waiting'])->toBe(2)
        ->and(json_encode($mine))->not->toContain('Tienda Ajena');

    $foreign = $this->actingAs($w->foreignOwner)->getJson($w->api($w->c, 'agency/overview'))->assertOk()->json();
    expect(collect($foreign['clients'])->pluck('id')->all())->toBe([$w->c->publicId()])
        ->and($foreign['clients'][0]['conversations']['waiting']['count'])->toBe(2)
        ->and($foreign['clients'][0]['conversations']['whatsapp']['state'])->toBe('down')
        ->and($foreign['totals']['waiting'])->toBe(2);

    // Ninguna agencia lee el panel desde el espacio de trabajo de un cliente que no es suyo.
    $this->actingAs($w->foreignOwner)->getJson($w->api($w->a, 'agency/overview'))->assertNotFound();
    $this->actingAs($w->member)->getJson($w->api($w->c, 'agency/overview'))->assertNotFound();
});
