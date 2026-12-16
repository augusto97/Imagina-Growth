<?php

declare(strict_types=1);

use App\Domain\Services\Leads\Support\LeadFacts;

/*
 * 0.61.0: los indicadores de leads mostraban «paid_social» y «paid_search» tal cual, porque los leads guardados antes de
 * la agrupación por red traen esos canales y no tenían nombre. Ahora todo canal conocido sale en palabras.
 */
it('nombra en palabras los canales de anuncios, también los de antes de la agrupación por red', function () {
    expect(LeadFacts::channelLabel('paid_social'))->toBe('anuncios en redes')
        ->and(LeadFacts::channelLabel('paid_search'))->toBe('anuncios en buscadores')
        ->and(LeadFacts::channelLabel('paid_meta'))->toBe('anuncios de Meta')
        ->and(LeadFacts::channelLabel('booking_page'))->toBe('la página de reservas')
        ->and(LeadFacts::channelLabel(null))->toBeNull()
        ->and(LeadFacts::channelLabel('canal_nuevo'))->toBe('canal_nuevo');
});
