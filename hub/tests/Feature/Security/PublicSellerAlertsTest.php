<?php

require_once __DIR__.'/../Leads/LeadsHelpers.php';

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\NoticeLog;

/*
 * 0.67.0, auditoría B10: un robot que llena formularios ya no manda un aviso por cada lead falso al celular o al correo
 * del vendedor. Hay un tope por espacio de trabajo y hora; pasado el tope sale un solo resumen en esa hora.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    $this->messages = FakeMessageDispatcher::install();
    leadsSettings($this, ['alerts' => ['on_new' => true]]);
    config(['igr-public.forms.seller_alerts_per_hour' => 3]);
});

it('con muchos leads nuevos en una hora avisa hasta el tope y después manda un solo resumen', function () {
    for ($i = 1; $i <= 6; $i++) {
        leadsForm($this, leadsContact($this, ['email' => "lead{$i}@robot.co"]));
    }

    $sent = array_map(fn (OutboundMessage $m) => $m->context['aviso']['titulo'], $this->messages->dispatched);
    expect($sent)->toBe(['Lead nuevo', 'Lead nuevo', 'Lead nuevo', 'Muchos leads seguidos'])
        ->and($this->messages->dispatched[3]->context['aviso']['url'])->toEndWith('/w/'.$this->ws->publicId().'/leads');
    expect(leadsRun($this, fn () => NoticeLog::query()->where('reason', 'rate_limited')->count()))->toBe(3);

    // A la hora siguiente vuelve a avisar de cada uno.
    $this->travel(61)->minutes();
    leadsForm($this, leadsContact($this, ['email' => 'persona@real.co']));
    expect(end($this->messages->dispatched)->context['aviso']['titulo'])->toBe('Lead nuevo');
});

it('el tope es de cada espacio de trabajo', function () {
    for ($i = 1; $i <= 4; $i++) {
        leadsForm($this, leadsContact($this, ['email' => "lead{$i}@robot.co"]));
    }
    $mine = count($this->messages->dispatched);

    $owner = $this->userWith2fa(['email' => 'otra@negocio.co']);
    $other = $this->workspaceFor($owner, 'Otro negocio');
    [$site] = $this->connectedSite($other, 'otro.co');
    $test = (object) ['ws' => $other, 'site' => $site];
    leadsSettings($test, ['alerts' => ['on_new' => true]]);
    $this->ws = $other;
    $this->site = $site;
    leadsForm($this, leadsContact($this, ['email' => 'cliente@otro.co']));

    expect(count($this->messages->dispatched))->toBe($mine + 1)
        ->and(end($this->messages->dispatched)->context['aviso']['titulo'])->toBe('Lead nuevo');
});
