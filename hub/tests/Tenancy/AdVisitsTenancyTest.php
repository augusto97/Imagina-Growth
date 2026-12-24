<?php

use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Support\AdVisitsFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Del anuncio a la persona que llegó (0.94.0): las citas, los chats, las visitas y el gasto de un espacio de trabajo nunca suman en otro,
 * aunque compartan el anuncio, la campaña y hasta el identificador del navegador.
 */

uses(AdVisitsFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    foreach (['a' => [3, 90000], 'b' => [5, 500000]] as $k => [$people, $spend]) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Clínica {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        $this->coveredMeta($ws);
        $this->adSpend($ws, '2026-12-01', 'C1', "Valoración {$k}", 'AD1', $spend);
        foreach (range(1, $people) as $i) {
            $c = $this->visitContact($ws, "P{$i}");
            $this->adChat($c, 'AD1', '2026-12-01 14:00:00');
            $this->visit($c, '2026-12-01 15:00:00', ['status' => 'completed']);
        }
        $web = $this->visitContact($ws, 'Web');
        $this->adVisit($ws, 'anon-compartido', $k === 'a' ? 'paid_google' : 'paid_tiktok', "Marca {$k}", '2026-12-01 10:00:00');
        $this->knownAs($ws, 'anon-compartido', $web, '2026-12-01 11:00:00');
        $this->visit($web, '2026-12-01 15:00:00', ['status' => 'completed']);
        $this->{$k} = (object) compact('owner', 'ws');
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo ve solo sus citas, su gasto y lo que trajo a los suyos', function () {
    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/measurement/ad-visits")->assertOk();
    expect($a->json('all.visits'))->toBe(4)->and($a->json('platforms'))->toBe(['meta', 'google'])->and($a->json('campaigns.0'))->toMatchArray(['name' => 'Valoración a', 'visits' => 3, 'cost_per_arrival' => '30000.00']);
    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/measurement/ad-visits")->assertOk();
    expect($b->json('all.visits'))->toBe(6)->and($b->json('platforms'))->toBe(['meta', 'tiktok'])->and($b->json('campaigns.0'))->toMatchArray(['name' => 'Valoración b', 'visits' => 5, 'cost_per_arrival' => '100000.00']);
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/measurement/ad-visits")->assertNotFound();
});

it('pedir el informe de B dentro del contexto de A no trae nada de A', function () {
    $to = CarbonImmutable::parse('2026-12-16 00:00:00', 'America/Bogota');
    $r = app(CurrentWorkspace::class)->run($this->a->ws, fn () => app(AdVisitsReport::class)->handle($this->b->ws, $to->subDays(30), $to));
    expect(json_encode($r))->not->toContain('Valoración a')->not->toContain('Marca a')->and($r['all']['visits'])->toBe(6);
});
