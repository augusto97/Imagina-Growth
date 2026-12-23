<?php

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Chat\BalanceAgentTool;
use App\Domain\Bookings\Chat\BookingAgentTools;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Payments\Models\PaymentLink;

require_once __DIR__.'/../Feature/Bookings/BalanceFixtures.php';

/*
 * Pagar lo que falta de una cita (0.82.0) no cruza negocios: ni con el token de la cita en la página de otro, ni con el agente
 * de otro, que tampoco se entera de que alguien más pide anticipos.
 */

it('la página y el agente de un negocio no abren ni cobran el saldo de otro', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $created = $this->mp->created();
    $mine = $this->workspaceFor($this->userWith2fa(), 'Mi negocio');
    [$site] = $this->connectedSite($mine);

    $page = "/p/{$site->public_key}/cita/{$a->manage_token}";
    $this->get($page)->assertNotFound();
    $this->getJson("{$page}/estado?volvio=1")->assertNotFound();
    $this->post("{$page}/saldo")->assertNotFound();

    bookingIn($mine, function () use ($mine, $a): void {
        expect(BalanceAgentTool::used())->toBeFalse();
        $settings = AgentSettings::query()->create(['workspace_id' => $mine->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(),
            'discount_rules' => ['enabled' => false]]);
        // Una persona de mi negocio que pide el saldo de la cita del otro, aunque la herramienta estuviera.
        $me = bookingContact($mine, ['email' => 'luis@example.com', 'phone' => '+573009998877']);
        $run = new AgentRun($mine, $settings, null, null, $me, false);
        expect(collect(app(BookingAgentTools::class)->for($run))->pluck('name')->all())->not->toContain(BalanceAgentTool::NAME)
            ->and(fn () => (app(BalanceAgentTool::class)->for($run)[0]->handler)(['appointment_id' => $a->publicId()]))->toThrow(InvalidArgumentException::class)
            ->and(BalanceBook::live($a))->toBeNull();
    });
    expect($this->mp->created())->toBe($created)->and(balanceOf($a))->toBe(balanceIs('56000.00', '0.00'))
        ->and(bookingIn($this->ws, fn () => PaymentLink::query()->where('kind', 'balance')->count()))->toBe(0);
});
