<?php

use App\Domain\Segments\Models\Segment;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Los grupos dicen para qué negocio son (0.84.0, U24): al elegir a quién va una campaña o cuándo empieza una automatización,
 * una clínica no ve los de compras («Nunca usan cupón») ni una tienda los de citas. Antes solo lo hacía la pantalla de grupos.
 */

uses(CampaignFixtures::class);

it('las opciones de campañas y de automatizaciones dicen de qué tipo de negocio es cada grupo', function (string $path) {
    $this->campaignWorkspace();
    $this->segmentOf('Vecinos del barrio', [$this->contact('Ana')]);
    // En automatizaciones solo entran los que se calculan solos.
    $this->inWs(fn () => Segment::query()->where('name', 'Vecinos del barrio')->update(['kind' => Segment::KIND_DYNAMIC]));
    $names = $this->inWs(fn () => Segment::query()->whereIn('system_key', ['never_coupon', 'appointment_attended'])->pluck('name', 'system_key'));

    $audience = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/{$path}")->assertOk()->json('segments'))->pluck('audience', 'name');

    expect($audience->all())->toMatchArray([$names['never_coupon'] => 'store', $names['appointment_attended'] => 'services', 'Vecinos del barrio' => null]);
})->with(['campaigns/options', 'flows/options']);
