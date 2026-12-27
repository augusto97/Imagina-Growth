<?php

declare(strict_types=1);

use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotIdeas;
use App\Domain\Intelligence\Ai\Features\Assistant\AssistantPlan;
use App\Domain\Intelligence\Ai\Features\Assistant\AssistantWorkspaceState;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatStore;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Surveys\Actions\NpsSurvey;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * Un negocio con la web que sea (0.95.0, docs/diseno/en-cualquier-web.md §5): Shopify con la línea de código, una página de servicios en Wix, WooCommerce
 * con la línea, una tienda con el plugin y además su página en Wix. A nadie se le ofrece lo que en su web no puede funcionar, a nadie se le pide
 * actualizar un plugin que no tiene, y lo que sí se puede sale igual que siempre.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Negocio');
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->type = fn (string $type) => ($this->in)(fn () => WorkspaceOnboarding::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['business_type' => $type]));
    $this->read = fn (string $path): array => (array) $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/{$path}")->assertOk()->json();
    $this->can = fn (): array => (array) app()->make(WorkspaceFeatures::class)->for($this->ws->fresh())['capabilities'];
});

/** El chat de una web, con su conversación. */
function webBusinessChat(object $test, Site $site): Conversation
{
    return ($test->in)(function () use ($test, $site): Conversation {
        $account = ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'web', 'provider' => 'web', 'external_id' => $site->id, 'display_name' => $site->host, 'status' => 'active']);

        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Ana']);

        return Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'last_message_at' => now()]);
    });
}

/** @return list<string> las herramientas del agente en esa conversación */
function webBusinessTools(object $test, ?Site $site, ?Conversation $conversation = null): array
{
    return ($test->in)(fn (): array => collect(app(AgentToolbox::class)->for(new AgentRun($test->ws, AgentSettings::current($test->ws->id), $site, $conversation, null, $conversation === null)))->pluck('name')->values()->all());
}

function webBusinessProduct(object $test, Site $site, string $id = '10'): void
{
    DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $site->id, 'external_id' => $id, 'type' => 'simple', 'name' => 'Lámpara', 'price' => '90000',
        'regular_price' => '90000', 'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => 'x', 'permalink' => "https://{$site->host}/p/{$id}"]);
}

it('el panel sabe qué puede cada negocio con sus webs', function () {
    expect(($this->can)())->toMatchArray(['store' => null, 'can' => null, 'orders' => null]);

    // Solo una página de servicios en Wix.
    $page = $this->scriptSite($this->ws, 'mipagina.com', 'wix');
    expect(($this->can)())->toMatchArray(['store' => false, 'services' => true, 'can' => [SiteCapabilities::WIDGETS, SiteCapabilities::VISITS, SiteCapabilities::PRODUCT_FEED], 'orders' => false]);

    // Shopify vende productos, pero sus pedidos no llegan.
    $page->forceFill(['platform' => 'shopify'])->save();
    expect(($this->can)())->toMatchArray(['store' => true, 'orders' => false])->and(($this->can)()['services'])->toBeFalse();

    // Con pedidos de antes (o por la API), sus pantallas siguen ahí.
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $page->id, 'external_id' => '1', 'status' => 'processing', 'is_paid' => true, 'paid_at' => now(),
        'currency' => 'COP', 'total' => '1000', 'total_ws' => '1000', 'created_at' => now(), 'updated_at' => now()]);
    expect(($this->can)()['orders'])->toBeTrue();
});

it('una tienda de WordPress con otra página en Wix sigue siendo una tienda, y puede lo de las dos', function () {
    $this->scriptSite($this->ws, 'mipagina.com', 'wix');
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    expect(($this->can)())->toMatchArray(['store' => true, 'services' => true, 'orders' => true, 'can' => SiteCapabilities::ALL])
        // La tienda manda, aunque la página se haya conectado antes.
        ->and(($this->in)(fn () => Site::query()->mainSite()->value('id')))->toBe($store->id);
});

it('un WordPress sin WooCommerce sigue como siempre: la tienda puede llegar mañana', function () {
    [$site] = $this->connectedSite($this->ws, 'corporativa.co');
    $site->forceFill(['platform' => 'wordpress'])->save();
    expect(($this->can)())->toMatchArray(['store' => false, 'services' => true, 'can' => null, 'orders' => null]);
});

it('entre una tienda con la línea y una página con el plugin responde la tienda; entre dos tiendas, la que manda sus pedidos', function () {
    [$page] = $this->connectedSite($this->ws, 'corporativa.co');
    $page->forceFill(['platform' => 'wordpress'])->save();
    $shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    expect(($this->in)(fn () => Site::query()->mainSite()->value('id')))->toBe($shop->id);
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    expect(($this->in)(fn () => Site::query()->mainSite()->value('id')))->toBe($store->id);
});

it('las estrategias que empiezan con un pedido no se le recomiendan a Shopify, y dicen por qué', function () {
    ($this->type)('store');
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $items = collect(($this->read)('strategies')['data'])->keyBy('key');

    expect($items['abandoned_cart']['relevant'])->toBeFalse();
    $store = collect($items['abandoned_cart']['requirements'])->firstWhere('key', 'store');
    expect($store['met'])->toBeFalse()->and($store['hint'])->toContain('se conectó con un código')->and($store['to'])->toBe('sitios/'.$site->publicId())
        ->and($items['web_chat']['relevant'])->toBeTrue()->and($items['web_chat']['status'])->not->toBe('needs_setup');

    $first = $items->filter(fn (array $s): bool => $s['recommended'] ?? false)->sortBy('rank')->keys()->all();
    expect($first)->toContain('web_chat', 'whatsapp_button')->not->toContain('abandoned_cart', 'second_purchase', 'cod_confirm', 'loyalty_program');
});

it('el quiz se puede con los productos de su archivo, y sin productos dice de dónde traerlos', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $need = fn (): array => collect(($this->read)('strategies/product_quiz')['requirements'])->firstWhere('key', 'catalog');
    expect($need()['met'])->toBeFalse()->and($need()['hint'])->toContain('archivo')->and($need()['to'])->toBe('sitios/'.$site->publicId());
    webBusinessProduct($this, $site);
    expect($need()['met'])->toBeTrue();
});

it('en WooCommerce las estrategias siguen igual', function () {
    ($this->type)('store');
    $this->connectedSite($this->ws, 'tienda.co');
    $this->scriptSite($this->ws, 'mipagina.com', 'wix');
    $items = collect(($this->read)('strategies')['data'])->keyBy('key');
    expect($items['abandoned_cart']['relevant'])->toBeTrue()->and(collect($items['abandoned_cart']['requirements'])->firstWhere('key', 'store')['met'])->toBeTrue()
        ->and($items['abandoned_cart']['recommended'])->toBeTrue();
});

it('«Para empezar» no espera un historial ni un carrito de una web que no los manda', function (string $platform, string $variant, string $flow) {
    $this->scriptSite($this->ws, 'mitienda.com', $platform);
    $res = ($this->read)('getting-started');
    $steps = collect($res['steps'])->keyBy('key');
    expect($res['variant'])->toBe($variant)->and($steps->keys()->all())->toBe(['connect_site', 'channel', 'flow', 'first_sale'])
        ->and($steps['connect_site']['done'])->toBeTrue()->and($steps['flow']['library_key'])->toBe($flow);
})->with([['shopify', 'store', 'service_lead'], ['wix', 'services', 'service_lead']]);

it('la primera venta de quien no manda pedidos es la que cierra en el chat', function () {
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'kind' => 'payment', 'status' => 'paid', 'concept' => 'Lámpara', 'amount' => '90000',
        'paid_amount' => '90000', 'currency' => 'COP', 'counts_in' => 'charge', 'paid_at' => now()]));
    $sale = collect(($this->read)('getting-started')['steps'])->firstWhere('key', 'first_sale');
    expect($sale['done'])->toBeTrue()->and($sale['count'])->toBe(1)->and($sale['revenue'])->toBe('90000.00');
});

it('las cifras de una tienda en Shopify son las de sus conversaciones: lo que le pagaron y sus contactos', function () {
    ($this->type)('store');
    $this->ws->forceFill(['vertical' => 'store'])->save();
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    // Un cobro por enlace que la persona pagó desde el chat: es una venta, aunque no haya un pedido ni un lead.
    ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => webBusinessChat($this, $site)->contact_id, 'provider' => 'mercadopago', 'kind' => 'payment', 'status' => 'paid', 'concept' => 'Lámpara',
        'amount' => '85000', 'paid_amount' => '85000', 'currency' => 'COP', 'counts_in' => 'charge', 'paid_at' => now()]));

    $home = ($this->read)('home');
    expect($home['kpis']['applicable'])->toBe(['revenue', 'leads', 'first_response_minutes', 'close_rate'])
        ->and((float) $home['kpis']['metrics']['revenue']['value'])->toBe(85000.0)
        ->and(array_keys($home['kpis']['series'][0]))->toEqualCanonicalizing(['date', 'revenue', 'leads'])
        ->and(StrategyContext::for($this->ws->fresh())->businessType())->toBe('store');
    $week = ($this->in)(fn () => app(WeeklyReport::class)->facts($this->ws->fresh(), CarbonImmutable::now('America/Bogota')->startOfWeek()));
    expect(array_column($week['numbers'], 'value', 'metric'))->toMatchArray(['revenue' => 85000.0, 'leads' => 0.0])->not->toHaveKeys(['orders', 'conversion_rate', 'appointments_booked']);
    $figures = array_column(($this->read)('sections/results')['figures'], 'value', 'key');
    expect($figures)->toHaveKey('sales_month')->and((float) $figures['sales_month'])->toBe(85000.0);

    // Un formulario de su web le deja un lead, aunque venda productos.
    Http::fake();
    $d = WidgetSchema::defaults('embedded_form');
    $widget = ($this->in)(fn () => OnsiteWidget::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Pide tu cotización', 'kind' => 'embedded_form', 'status' => 'active', 'design' => $d['design'], 'content' => $d['content'],
        'variants' => [['key' => 'a', 'weight' => 100, 'design' => $d['design'], 'content' => $d['content']]], 'targeting' => $d['targeting'], 'consent_config' => $d['consent_config'], 'coupon_config' => $d['coupon_config']]));
    $this->call('POST', "/p/{$site->public_key}/widgets/{$widget->publicId()}/submit", [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://mitienda.com', 'REMOTE_ADDR' => '181.50.3.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        json_encode(['anonymous_id' => 'aid-1', 'step' => 1, 'fields' => ['name' => 'Laura', 'email' => 'laura@correo.co', 'phone' => '3001234567'], 'consents' => []]))->assertOk();
    expect(DB::table('leads')->where('workspace_id', $this->ws->id)->where('origin', 'form')->count())->toBe(1);
});

it('en los planes cuenta por contactos; con una tienda que manda pedidos, por pedidos', function () {
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $plan = PlanCatalog::findOrDefinition('crecimiento');
    expect((new PlanResolver)->measured($this->ws->fresh(), $plan)['metric'])->toBe('contacts');
    $this->connectedSite($this->ws, 'tienda.co');
    expect((new PlanResolver)->measured($this->ws->fresh(), $plan)['metric'])->toBe('orders');
});

it('un cupón se promete solo donde alguien lo puede crear', function () {
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    expect(($this->in)(fn () => CampaignCoupon::siteAvailable($this->ws->id)))->toBeFalse()
        ->and(($this->read)('onsite/options')['coupons'])->toBeFalse();
    $this->connectedSite($this->ws, 'tienda.co');
    expect(($this->in)(fn () => CampaignCoupon::siteAvailable($this->ws->id)))->toBeTrue();
});

it('el agente no ofrece preguntarle a la tienda lo que por ahí no se puede', function () {
    $shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $tools = webBusinessTools($this, $shop);
    expect($tools)->toContain('search_products')->not->toContain('create_checkout_link', 'get_order_status', 'request_order_change', 'get_loyalty_balance');

    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    expect(webBusinessTools($this, $store))->toContain('search_products', 'get_product', 'create_checkout_link', 'get_order_status');
});

it('en la página de Wix de un negocio con tienda, el agente vende desde la tienda', function () {
    $page = $this->scriptSite($this->ws, 'mipagina.com', 'wix');
    [$store] = $this->connectedSite($this->ws, 'tienda.co');
    $chat = webBusinessChat($this, $page);
    $of = fn (): ?string => ($this->in)(fn () => ChatStore::of($this->ws->id, $chat)?->id);
    expect($of())->toBe($store->id)
        // Pero la persona está en la página: lo que está mirando se busca ahí.
        ->and(($this->in)(fn () => (new AgentRun($this->ws, AgentSettings::current($this->ws->id), $store, $chat, null, false))->web()?->id))->toBe($page->id);

    // Si la página vende lo suyo (trae sus productos de un archivo), responde por ella misma.
    webBusinessProduct($this, $page);
    expect($of())->toBe($page->id);
});

it('en Shopify el agente vende lo de Shopify, aunque haya otra tienda', function () {
    $shop = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $this->connectedSite($this->ws, 'tienda.co');
    $chat = webBusinessChat($this, $shop);
    expect(($this->in)(fn () => ChatStore::of($this->ws->id, $chat)?->id))->toBe($shop->id);
});

it('a nadie sin nuestro plugin se le pide actualizarlo', function (string $platform) {
    $this->scriptSite($this->ws, 'mitienda.com', $platform);
    foreach (['onsite/options', 'onsite/push', 'reviews/settings', 'reviews/questions', 'referrals/program', 'loyalty', 'shipping', 'cases/form', 'onsite-commerce/recommendations', 'inbox/settings', 'consent/banners', 'agent/help-page', 'home', 'home/brief', 'strategies'] as $path) {
        $body = json_encode(($this->read)($path), JSON_UNESCAPED_UNICODE);
        expect($body)->not->toMatch('/ctualiza[^"]{0,40}plugin/iu', $path)
            ->and($body)->not->toMatch('/"(?:look_)?old_(?:sites|style_sites)":\[[^\]]/', $path);
    }
})->with(['shopify', 'wix', 'woocommerce']);

it('la API recibe los eventos de un negocio en Shopify, que no son de WordPress', function () {
    apiEntitlements();
    $this->useIngestInfrastructure();
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    [$token] = apiToken($this->ws, ['events:write']);
    $this->postJson('/api/v1/events', ['events' => [['event' => 'custom.cotizacion_enviada', 'identity' => ['email' => 'ana@ejemplo.com'], 'properties' => ['valor' => 120000]]]], apiHeaders($token))->assertStatus(202)->assertJsonPath('accepted', 1);
    $this->runWorker();
    expect($this->chRows($this->ws, 'SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32}'))->toHaveCount(1);
});

it('«Pregúntale a la IA» no manda a buscar un plugin a quien no lo tiene', function () {
    $site = $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $facts = fn (): array => app(AssistantWorkspaceState::class)->facts($this->ws->fresh(), true);
    expect($facts()['web'])->toContain('con el código')->and($facts()['historial_importado'])->toBe('no aplica');
    $site->forceFill(['status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null])->save();
    expect(json_encode(AssistantPlan::steps($facts()), JSON_UNESCAPED_UNICODE))->toContain('pega el código y ábrela')->not->toContain('plugin');
});

it('las ideas para escribirles a sus clientes salen de quien preguntó, no de quien dejó un carrito', function () {
    ($this->type)('store');
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    ($this->in)(function (): void {
        foreach (['leads_open' => 40, 'leads_hot' => 12, 'appointment_no_show' => 30, 'rfm_champions' => 50, 'abandoned_cart_7d' => 25] as $key => $n) {
            Segment::query()->where('system_key', $key)->update(['member_count' => $n, 'last_computed_at' => now()]);
        }
    });
    $keys = fn (): array => ($this->in)(fn (): array => array_column(CopilotIdeas::for($this->ws->fresh(), CarbonImmutable::parse('2026-07-20', 'America/Bogota')), 'key'));
    expect(array_values(array_diff($keys(), ['moment'])))->toBe(['leads_open', 'hot_leads']);
    ($this->type)('both');
    expect($keys())->toContain('no_show')->not->toContain('abandoned_cart');
});

it('sus encuestas salen al ganar un lead, porque ahí no llega ningún pedido', function () {
    ($this->type)('store');
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $survey = ($this->in)(fn () => app(NpsSurvey::class)->for($this->ws->fresh(), 'csat'));
    expect($survey->trigger['after'])->toBe('lead_won')->and($survey->questions['question'])->toContain('compra');
});

it('un equipo de agentes sin pedidos: Cobranza dice por qué no, y Soporte no promete que los revisa', function () {
    ($this->type)('store');
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $templates = collect(($this->read)('agent/agents')['templates'])->keyBy('role');
    expect($templates['collections']['available'])->toBeFalse()->and($templates['collections']['reason'])->toContain('no llegan aquí')
        ->and($templates['sales']['available'])->toBeTrue()->and($templates['support']['available'])->toBeTrue()
        ->and($templates['support']['description'])->not->toContain('pedidos');
    // Con una tienda en WooCommerce, los de siempre.
    $this->connectedSite($this->ws, 'tienda.co');
    $templates = collect(($this->read)('agent/agents')['templates'])->keyBy('role');
    expect($templates['collections']['available'])->toBeTrue()->and($templates['support']['description'])->toContain('pedidos');
});

it('las recomendaciones dicen qué revisan de verdad: sin pedidos, nada de carritos ni de clientes que compran', function (string $platform) {
    $this->scriptSite($this->ws, 'mitienda.com', $platform);
    $settings = ($this->read)('insights/settings');
    expect(array_column($settings['assumptions'], 'key'))->toBe(['chat_link_recovery_rate'])
        ->and(array_column($settings['detectors'], 'key'))->toContain('chats_waited', 'leads_unanswered', 'whatsapp_quality')
        ->not->toContain('cart_abandonment_products', 'valuable_at_risk', 'data_drift', 'essential_flow_inactive');
    $this->connectedSite($this->ws, 'tienda.co');
    $settings = ($this->read)('insights/settings');
    expect($settings['detectors'])->toHaveCount(30)->and($settings['assumptions'])->toHaveCount(9);
})->with(['shopify', 'wix']);

it('la biblioteca no le recomienda una automatización que regala un cupón que nadie puede crear', function () {
    ($this->type)('store');
    $this->ws->forceFill(['vertical' => 'store'])->save();
    $this->scriptSite($this->ws, 'mitienda.com', 'shopify');
    $flows = collect(($this->read)('flows/library')['data'])->keyBy('key');
    expect($flows->where('needs_orders', false)->whereNotNull('discount')->keys()->all())->toBe([])
        ->and($flows->whereNotNull('rank')->sortBy('rank')->keys()->all())->toBe(['service_lead', 'quote_followup', 'browse_abandonment']);
});
