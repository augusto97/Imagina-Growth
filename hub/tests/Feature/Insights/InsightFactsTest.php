<?php

require_once __DIR__.'/InsightsHelpers.php';

use App\Domain\Intelligence\Insights\Queries\TopInsights;
use App\Domain\Intelligence\Insights\Support\InsightFacts;
use App\Domain\Intelligence\Models\Insight;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Los datos de una recomendación como los lee una persona (0.84.0, R9): sin las claves que solo usa el hub y con los
 * valores en palabras. Que cada dato tenga nombre lo revisa `insightsOf` en las pruebas de todos los detectores.
 */

/** @param array<string, mixed> $facts */
function factsInsight(string $detector, array $facts): Insight
{
    return (new Insight)->forceFill(['detector_key' => $detector, 'facts' => $facts]);
}

it('quita lo que solo usa el hub y pone los valores en palabras', function () {
    expect(InsightFacts::of(factsInsight('conversion_drop', [
        'metric' => 'checkout', 'dimension' => 'device', 'value' => 'mobile', 'relative_drop' => 0.3, 'z' => 3.2, 'p_value' => 0.001, 'timezone' => 'America/Bogota',
        'recent' => ['hits' => 10, 'n' => 100, 'rate' => 0.1], 'magnitude' => 2.0,
        'site_changes' => [['changed' => 'WooCommerce', 'change' => 'wc_updated', 'to_version' => '10.1', 'date' => '2026-12-20']],
    ])))->toBe(['metric' => 'Checkout', 'dimension' => 'Dispositivo', 'value' => 'Celular', 'relative_drop' => 0.3,
        'recent' => ['hits' => 10, 'n' => 100, 'rate' => 0.1],
        'site_changes' => [['changed' => 'WooCommerce', 'change' => 'Se actualizó WooCommerce', 'to_version' => '10.1', 'date' => '2026-12-20']]])
        // Todo el sitio: no hay un «cuál».
        ->and(InsightFacts::of(factsInsight('conversion_drop', ['metric' => 'cart', 'dimension' => 'all', 'value' => 'all'])))->toBe(['metric' => 'Carrito', 'dimension' => 'Todo el sitio'])
        ->and(InsightFacts::of(factsInsight('conversion_drop', ['metric' => 'payment', 'dimension' => 'payment', 'value' => 'wompi'])))->toBe(['metric' => 'Pago', 'dimension' => 'Forma de pago', 'value' => 'wompi'])
        // Las guardadas antes de la 0.84.0 traían los días que faltaban y las claves del calendario.
        ->and(InsightFacts::of(factsInsight('commercial_moment', ['moment' => 'navidad', 'moment_name' => 'Navidad', 'date' => '2026-12-24', 'days_left' => 3, 'send_on' => '2026-12-10',
            'channel' => null, 'template_key' => 'gal_promotion', 'audience' => 'all_contacts', 'for' => 'store'])))->toBe(['moment_name' => 'Navidad', 'date' => '2026-12-24', 'send_on' => '2026-12-10'])
        ->and(InsightFacts::of(factsInsight('payment_method', ['payment_method' => 'wompi_pse', 'payment_method_title' => 'PSE', 'aov' => 90000])))->toBe(['payment_method_title' => 'PSE', 'aov' => 90000])
        ->and(InsightFacts::of(factsInsight('channel_ltv', ['channels' => [['channel' => 'paid_meta', 'customers' => 30], ['channel' => 'web_chat', 'customers' => null]], 'best_channel' => 'organic_search'])))
        ->toBe(['channels' => [['channel' => 'Meta Ads', 'customers' => 30], ['channel' => 'El chat de la web', 'customers' => null]], 'best_channel' => 'Búsqueda orgánica'])
        ->and(InsightFacts::of(factsInsight('whatsapp_quality', ['quality_rating' => 'YELLOW', 'messaging_limit_tier' => 'TIER_2K'])))->toBe(['quality_rating' => 'Amarillo (media)', 'messaging_limit_tier' => '2.000 personas al día'])
        ->and(InsightFacts::of(factsInsight('whatsapp_quality', ['messaging_limit_tier' => 'TIER_UNLIMITED'])))->toBe(['messaging_limit_tier' => 'Sin límite'])
        ->and(InsightFacts::of(factsInsight('essential_flow_inactive', ['flow_status' => 'missing', 'second_purchase_flow' => 'paused'])))->toBe(['flow_status' => 'No la tienes', 'second_purchase_flow' => 'En pausa'])
        ->and(InsightFacts::of(factsInsight('viewed_not_bought', ['products' => [['product_id' => '7', 'stock_status' => 'outofstock']]])))->toBe(['products' => [['product_id' => '7', 'stock_status' => 'Agotado']]])
        ->and(InsightFacts::of(factsInsight('conversions_failing', ['platform' => 'ga4'])))->toBe(['platform' => 'Google Analytics'])
        // Un valor que no conocemos se deja como viene.
        ->and(InsightFacts::of(factsInsight('conversions_failing', ['platform' => 'otra'])))->toBe(['platform' => 'otra']);
});

it('la pantalla y la IA reciben los mismos datos, en palabras', function () {
    insightsSetUp($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->create(['detector_key' => 'conversion_drop', 'fingerprint' => 'x', 'severity' => 'critical', 'title' => 'Bajó el checkout',
        'facts' => ['metric' => 'checkout', 'dimension' => 'all', 'value' => 'all', 'z' => 3.1, 'timezone' => 'America/Bogota'], 'status' => 'new', 'valid_until' => now()->addWeek()]));
    $facts = ['metric' => 'Checkout', 'dimension' => 'Todo el sitio'];
    $shown = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights")->assertOk()->json('data.0.facts');
    expect($shown)->toBe($facts)->and(app(CurrentWorkspace::class)->run($this->ws, fn () => TopInsights::facts($this->ws)[0]['facts']))->toBe($facts);
});
