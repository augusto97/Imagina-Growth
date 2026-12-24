<?php

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Support\SecondPurchaseDays;
use App\Domain\Templates\Library\TemplateLibrary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * Cero claves técnicas en las automatizaciones (0.28.0, revisión de módulos M4): cada texto de la biblioteca se ve por
 * su nombre y «Segunda compra» dice cuántos días son lo normal en la tienda.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    $this->strategyWorld();
});

it('cada texto que usan los flujos tiene en la SPA el mismo nombre legible de la biblioteca, sin claves', function () {
    $texts = json_decode((string) file_get_contents(resource_path('js/locales/es-CO/flows.json')), true)['flows'];
    foreach (FlowLibrary::TEMPLATE_KEYS as $key) {
        $name = $texts['templateKeys'][$key] ?? null;
        expect($name)->toBe(TemplateLibrary::entry($key)['name'] ?? null, $key)->not->toContain('_');
    }
    // La ayuda del paso sin plantilla dice el nombre, no la clave.
    expect($texts['config']['libraryKey'])->toContain('$t(flows.templateKeys.{{key}}');
});

/*
 * Lo que dice cada tarjeta de «Nueva automatización» (y de «Negocio listo por oficio», 0.89.0) lo lee el dueño antes de decidir: a
 * quién le escribe, cuándo y qué le dice, sin nombres de campos, siglas ni palabras de la app.
 */
it('la descripción de cada automatización de la biblioteca está en palabras del dueño de un negocio', function () {
    $ours = '/(?<![\p{L}\p{N}])(leads?|nps|clv|checkout|event_date|n días|hibernando|tope de frecuencia|canje|detractores|orígenes|disparador|pse|efecty|nequi|correos de valor)(?![\p{L}\p{N}])|\w_\w/iu';
    foreach ([...FlowLibrary::all(), FlowLibrary::find('ai_reactivate')] as $flow) {
        $text = (string) $flow['description'];
        expect(preg_match($ours, $text, $m))->toBe(0, "{$flow['key']}: dice «".($m[0] ?? '').'»')
            ->and(mb_strlen($text))->toBeGreaterThan(40, $flow['key'])->toBeLessThan(261, $flow['key'])
            ->and($text)->toEndWith('.');
    }
});

/** Un cliente con su primera compra y, si `$after` no es null, la segunda `$after` días después. */
function secondPurchaseCustomer($test, ?int $after): void
{
    $contact = strtoupper((string) Str::ulid());
    DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $test->ws->id, 'lifecycle_stage' => 'customer', 'created_at' => now(), 'updated_at' => now()]);
    $first = now()->subDays(200);
    foreach (array_filter([1 => $first, 2 => $after !== null ? $first->copy()->addDays($after) : null]) as $index => $at) {
        DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'contact_id' => $contact,
            'external_id' => Str::random(10), 'order_index' => $index, 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => 100000,
            'total_ws' => 100000, 'created_at' => $at]);
    }
}

it('«Segunda compra»: lo normal en la tienda con su número real, o 45 días mientras hay pocas segundas compras', function () {
    expect(SecondPurchaseDays::for($this->ws->id))->toBe(['days' => 45, 'measured' => false]);

    foreach (range(1, 21) as $i) {
        secondPurchaseCustomer($this, $i <= 11 ? 30 : 60);
    }
    expect(SecondPurchaseDays::for($this->ws->id))->toBe(['days' => 30, 'measured' => true]);

    // El constructor lo recibe para decirlo en palabras.
    $options = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/flows/options")->assertOk()->json();
    expect($options['second_purchase'])->toBe(['days' => 30, 'measured' => true]);
});

it('lo normal de una tienda no se mezcla con las compras de otra', function () {
    foreach (range(1, 21) as $i) {
        secondPurchaseCustomer($this, 20);
    }
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');

    expect(SecondPurchaseDays::for($this->ws->id)['days'])->toBe(20)
        ->and(SecondPurchaseDays::for($otherWs->id))->toBe(['days' => 45, 'measured' => false]);
});
