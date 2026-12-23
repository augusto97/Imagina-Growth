<?php

use App\Domain\Bookings\Chat\BookingAgentTools;
use App\Domain\Bookings\Chat\PackageAgentTools;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePageLink;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Inbox\Tasks\ChatActions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Bookings/PackageFixtures.php';

/*
 * Comprar y usar paquetes desde la página, el chat y el agente (0.83.0) no cruza negocios: ni el paquete de otro en mi página, ni su compra
 * con su clave, ni las herramientas de mi agente, que tampoco se entera de que alguien más vende paquetes.
 */

it('la página, el agente y las acciones de un negocio no ven ni venden los paquetes de otro', function () {
    config(['app.url' => 'https://growth.example.test']);
    packageSetup($this); // el otro negocio, con un paquete vendido y uno por pagar
    $bought = packageBought($this);
    $pending = packageLink($this);
    $created = $this->mp->created();
    $mine = $this->workspaceFor($this->userWith2fa(), 'Mi negocio');
    $this->connectedSite($mine);
    $service = bookingService($mine);
    $me = bookingContact($mine, ['first_name' => 'Luz', 'email' => 'luz@example.com', 'phone' => '+573009998877']);
    $page = '/p/'.bookingIn($mine, fn () => BookingSettings::publicKey($mine));

    $this->get("{$page}/reservar")->assertOk()->assertDontSee($this->package->name)->assertDontSee('paquete');
    $this->get("{$page}/reservar/paquete/{$this->package->publicId()}")->assertNotFound();
    $this->post("{$page}/reservar/paquete/{$this->package->publicId()}", ['name' => 'Luz', 'phone' => '300 999 8877', 'client_id' => (string) Str::uuid(), 't' => bookingStamp($mine)])->assertNotFound();
    foreach ([$bought, $pending->purchase] as $purchase) {
        $path = "{$page}/cita/paquete/".PackagePageLink::token($purchase);
        $this->get($path)->assertNotFound();
        $this->getJson("{$path}/estado?volvio=1")->assertNotFound();
    }

    bookingIn($mine, function () use ($mine, $me): void {
        $settings = AgentSettings::query()->create(['workspace_id' => $mine->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(),
            'discount_rules' => ['enabled' => false], 'charges' => ['enabled' => true]]);
        $run = new AgentRun($mine, $settings, null, null, $me, false);
        $run->organizing = true;
        $names = fn (): array => collect(app(BookingAgentTools::class)->for($run))->pluck('name')->all();
        expect(app(BookingRules::class)->packagesInUse())->toBeFalse()->and(array_intersect($names(), [PackageAgentTools::MINE, PackageAgentTools::FOR_SALE, PackageAgentTools::SEND]))->toBe([]);

        // Con uno propio, mi agente solo ve y vende ese, y la persona no hereda los de nadie.
        $own = BookingPackage::query()->create(['workspace_id' => $mine->id, 'name' => 'Mío', 'service_ids' => [], 'sessions' => 3, 'price' => '100000']);
        $tools = collect(app(PackageAgentTools::class)->for($run))->keyBy('name');
        expect(($tools[PackageAgentTools::MINE]->handler)([])['packages'])->toBe([])->and($tools->has(PackageAgentTools::FOR_SALE))->toBeFalse();
        $own->delete();
        $account = ChannelAccount::query()->create(['workspace_id' => $mine->id, 'channel' => 'whatsapp', 'external_id' => 'mio-1', 'provider' => 'zender', 'display_name' => 'WhatsApp', 'config' => [], 'status' => 'active']);
        $chat = Conversation::query()->create(['workspace_id' => $mine->id, 'contact_id' => $me->id, 'channel_account_id' => $account->id, 'status' => 'open']);
        expect(array_column(app(ChatActions::class)->for($mine, $chat)['actions'], 'key'))->not->toContain('package');
    });

    // Mi agente con el id del paquete del otro, aunque venda uno propio.
    bookingIn($mine, function () use ($mine, $me, $service): void {
        BookingPackage::query()->create(['workspace_id' => $mine->id, 'name' => 'Mío', 'service_ids' => [$service->id], 'sessions' => 3, 'price' => '100000']);
        PaymentAccount::query()->create(['workspace_id' => $mine->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP', 'country' => 'CO',
            'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]);
        $run = new AgentRun($mine, AgentSettings::current($mine->id), null, null, $me, false);
        $run->organizing = true;
        $tools = collect(app(PackageAgentTools::class)->for($run))->keyBy('name');
        expect(array_column(($tools[PackageAgentTools::FOR_SALE]->handler)([])['packages'], 'name'))->toBe(['Mío'])
            ->and(($tools[PackageAgentTools::SEND]->handler)(['package_id' => $this->package->publicId()])['ok'])->toBeFalse()
            ->and(PackagePurchase::query()->count())->toBe(0)->and(PaymentLink::query()->count())->toBe(0);
    });
    expect($this->mp->created())->toBe($created)->and(bookingIn($this->ws, fn () => PackagePurchase::query()->count()))->toBe(2);
});
