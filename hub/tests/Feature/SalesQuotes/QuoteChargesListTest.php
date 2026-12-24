<?php

use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Workspaces\Enums\WorkspaceRole;

require_once __DIR__.'/QuotePageFixtures.php';

/*
 * «Cobros» y su archivo dicen de qué cotización es cada pago (0.92.0, docs/diseno/venta-en-el-chat.md §11).
 */

beforeEach(function () {
    sqtSetup($this);
    $this->charges = "/api/w/{$this->ws->publicId()}/payments/links";
});

it('cada cobro dice de qué cotización es y la abre, también el que inició el cliente desde su página', function () {
    $quote = sqtSent($this);
    sqpSign($this, $quote)->assertRedirect();
    sqpPost($this, $quote, 'pagar')->assertStatus(303);

    $row = $this->actingAs($this->owner)->getJson($this->charges)->assertOk()->json('data.0');
    expect($row['quote'])->toBe(['id' => $quote->publicId(), 'number' => 1, 'path' => 'leads?tab=cotizaciones&cotizacion='.$quote->publicId()])
        ->and($row['origin'])->toBe('quote')->and($row['sent_by'])->toBe(['kind' => 'quote', 'name' => null])->and($row['concept'])->toBe('Anticipo · Pintar la casa');

    // Los demás cobros no dicen nada de una cotización.
    $other = sqtDraft($this);
    expect($this->getJson($this->charges.'?q=Pintar')->assertOk()->json('data'))->toHaveCount(1)->and($other->number)->toBeNull();
});

it('se busca por el número de la cotización', function () {
    $quote = sqtSent($this);
    sqtSent($this, ['title' => 'Otra cosa']);
    sqtCharge($this, $quote);
    $ids = fn (string $q): array => array_column($this->actingAs($this->owner)->getJson($this->charges.'?q='.urlencode($q))->assertOk()->json('data'), 'id');

    expect($ids('Cotización 1'))->toHaveCount(1)->and($ids('cotizacion 1'))->toHaveCount(1)->and($ids('cotización 2'))->toBe([]);
});

it('quien mandó la cotización ve lo que le pagan aunque el chat sea de otro; los demás asesores no', function () {
    [$laura, $mateo] = [$this->addMember($this->ws, WorkspaceRole::Agent, true), $this->addMember($this->ws, WorkspaceRole::Agent, true)];
    $quote = sqtDraft($this, [], null, ['userId' => $laura->id]);
    sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'whatsapp', $laura->id));
    paidPay($this, sqtCharge($this, $quote, 'quote'));

    expect($this->actingAs($laura)->getJson($this->charges.'?state=paid')->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->actingAs($mateo)->getJson($this->charges.'?state=paid')->assertOk()->json('data'))->toBe([]);
});

it('el archivo trae el número de la cotización de cada pago', function () {
    $quote = sqtSent($this);
    paidPay($this, sqtCharge($this, $quote, 'quote'));
    $rows = array_map('str_getcsv', array_filter(explode("\n", substr($this->actingAs($this->owner)->get($this->charges.'/export?state=paid')->assertOk()->streamedContent(), 3))));

    expect(array_slice($rows[0], -1))->toBe(['cotizacion'])->and(array_slice($rows[1], -1))->toBe(['1'])
        ->and($rows[1][array_search('lo_mando', $rows[0], true)])->toBe('Desde su cotización')->and($rows[1][array_search('tipo', $rows[0], true)])->toBe('Anticipo');
});
