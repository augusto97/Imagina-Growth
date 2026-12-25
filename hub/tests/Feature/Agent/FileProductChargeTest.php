<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;
use Tests\Support\FeedFiles;
use Tests\Support\FileShop;

/*
 * Cobrar lo que alguien quiere comprar en una tienda que no está en vivo (0.95.0, docs/inteligencia.md §6.33): el agente deja listo qué, cuántos y
 * cuánto, y una persona lo revisa en el chat y lo manda con un toque. Nunca cobra solo con esos precios.
 */

uses(TeamApprovalFixtures::class, FileShop::class);

beforeEach(function () {
    $this->travelTo('2026-12-23 15:30:00'); // miércoles, 10:30 a. m. en Bogotá
    $this->setUpTeamApprovals();
    $this->site = $this->fileShop($this->ws, $this->owner);
    ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
    Http::fake(['api.mercadopago.com/*' => Http::response(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=1'], 201)]);
    $this->links = fn (): array => ($this->in)(fn () => PaymentLink::query()->orderBy('id')->get()->all());
    /** @param list<array{0: string, 1: int}> $products */
    $this->wantsToPay = function (array $products, string $reply = 'Déjame confirmar ese cobro con el equipo y te cuento por aquí.', string $says = 'Sí, quiero pagarte por aquí'): FakeAiGateway {
        $ai = FakeAiGateway::install()->callTool('prepare_product_charge', ['products' => array_map(fn (array $p) => ['product_id' => $p[0], 'quantity' => $p[1]], $products)])->reply($reply);
        $this->says($says);

        return $ai;
    };
    $this->out = fn (): array => (array) json_decode((string) $this->lastTurn()->tool_calls[0]['output'], true);
    // Una prueba (`Pruébalo`): lo mismo sin mandar nada.
    $this->trial = fn (array $products): array => ($this->in)(function () use ($products) {
        $run = new AgentRun($this->ws, AgentSettings::current($this->ws->id), $this->site, null, null, true);
        [$run->organizing, $run->asksPermission] = [true, 'preview'];

        return (collect(app(AgentToolbox::class)->for($run))->firstWhere('name', 'prepare_product_charge')->handler)(['products' => $products]);
    });
});

afterEach(fn () => FeedFiles::clean());

it('deja el cobro listo con la cuenta hecha, y quien lo revisa lo manda con un toque', function () {
    ($this->wantsToPay)([['T40N', 2], ['BOLSO', 1]]);

    $q = $this->question();
    expect(($this->links)())->toBe([])->and($q->proposal['name'])->toBe('Cobrar lo que quiere comprar')->and($q->proposal['system'])->toBe('tu cuenta de cobros')
        ->and(array_column($q->proposal['fields'], 'text', 'label'))->toBe([
            'Qué se cobra' => 'Tenis urbanos (40, Negro) × 2 + Bolso de mano', 'Valor' => '$499.800',
            'En el catálogo' => "Tenis urbanos (40, Negro) × 2 a \$189.900\nBolso de mano a \$120.000\nVisto en la tienda hoy a las 10:30 a. m.\nNo dice si hay Bolso de mano",
        ])->and(array_column($q->proposal['fields'], 'editable', 'key'))->toBe(['concept' => true, 'amount' => true, 'catalog' => false])
        ->and(last($this->received()))->toBe('Déjame confirmar ese cobro con el equipo y te cuento por aquí.')
        ->and(($this->out)())->toMatchArray(['ok' => false, 'asked' => true, 'approval' => true, 'total' => '499800.00']);

    FakeAiGateway::install()->reply('¡Listo! Son $499.800 y los pagas en este enlace.');
    $this->allow($q)->assertOk();
    $link = ($this->links)()[0];
    expect($link->amount)->toBe('499800.00')->and($link->concept)->toBe('Tenis urbanos (40, Negro) × 2 + Bolso de mano')->and($link->created_by)->toBe($this->owner->id)->and($link->created_via)->toBe('ai')
        ->and(last($this->received()))->toContain('$499.800')->toContain('https://go.test/c/');

    // Se lo pide otra vez sin haber pagado: el mismo enlace, sin volver a preguntar.
    ($this->wantsToPay)([['T40N', 2], ['BOLSO', 1]], 'Claro, este es tu enlace: son $499.800.', '¿Me lo mandas otra vez?');
    expect(($this->links)())->toHaveCount(1)->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(1)->and(last($this->received()))->toContain('https://go.test/c/');
});

it('quien lo revisa puede cambiar el valor si el precio ya no es ese', function () {
    ($this->wantsToPay)([['T40N', 1]]);
    FakeAiGateway::install()->reply('¡Listo! Hoy están en $199.900. Aquí los pagas.');
    $this->allow($this->question(), ['changes' => ['amount' => '199900']])->assertOk();

    expect(($this->links)()[0]->amount)->toBe('199900.00')->and(last($this->received()))->toContain('$199.900');
});

it('si no se puede cobrar por aquí, comparte el enlace de siempre y no deja nada a medias', function () {
    $try = function (array $products): array {
        ($this->wantsToPay)($products, 'Aquí lo compras: https://mitienda.com/products/tenis-urbanos');

        return ($this->out)();
    };
    // Agotado, sin precio, sin decir cuál talla, uno que no existe y demasiados.
    expect($try([['T41N', 1]])['note'])->toContain('agotado')
        ->and($try([['BUFANDA', 1]]))->toMatchArray(['ok' => false, 'products' => [['name' => 'Bufanda de lana', 'url' => 'https://mitienda.com/products/p-BUFANDA']]])
        ->and(array_column($try([['g:TENIS', 1]])['variations'], 'id'))->toBe(['T38N', 'T40N', 'T40B'])
        ->and($try([['NO-EXISTE', 1]])['note'])->toContain('search_products')
        ->and($try([['T40N', 500]])['ok'])->toBeFalse()
        ->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0)->and(($this->links)())->toBe([]);
});

it('si la cuenta cobra en otra moneda, o no hay cuenta, se compra en la tienda', function () {
    $site = $this->fileShop($this->ws, $this->owner, [FeedFiles::item('1', 'Reloj importado', '45.00 USD'), FeedFiles::item('2', 'Reloj de pared', '90000 COP')], 'relojes.com');
    $this->site->forceFill(['status' => 'removed'])->save();
    $this->site = $site;
    expect(($this->trial)([['product_id' => '1', 'quantity' => 1]]))->toMatchArray(['ok' => false, 'products' => [['name' => 'Reloj importado', 'url' => 'https://mitienda.com/products/p-1']]])
        ->and(($this->trial)([['product_id' => '2', 'quantity' => 1]]))->toMatchArray(['asked' => true, 'simulated' => true]);

    ($this->in)(fn () => PaymentAccount::query()->update(['status' => 'disabled']));
    $ai = FakeAiGateway::install()->reply('¡Hola!');
    $this->says('Hola');
    expect($ai->requests[0]['tools'])->not->toContain('prepare_product_charge')->and($ai->requests[0]['request']->system)->toContain('Tampoco cobras');
});

it('si no hay quién lo revise, el chat no se pasa a nadie: va el enlace del producto', function () {
    // Ya esperan otras respuestas en ese chat.
    foreach (range(1, 2) as $i) {
        FakeAiGateway::install()->callTool('ask_team', self::ask("¿Tienen la garantía número {$i}?"))->reply('Lo confirmo con el equipo y te cuento por aquí.');
        $this->says("¿Tienen la garantía número {$i}?");
    }
    $before = ($this->in)(fn () => TeamQuestion::query()->count());
    ($this->wantsToPay)([['T40N', 1]], 'Los compras aquí: https://mitienda.com/products/tenis-urbanos?variant=T40N');

    expect(($this->out)())->toMatchArray(['ok' => false, 'products' => [['name' => 'Tenis urbanos', 'url' => 'https://mitienda.com/products/tenis-urbanos?variant=T40N']]])
        ->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe($before)->and(($this->in)(fn () => Conversation::query()->sole()->handoff_reason))->toBeNull()
        ->and(last($this->received()))->toStartWith('Los compras aquí: https://go.test/c/');
});

it('si cambia de idea, el cobro nuevo reemplaza al que esperaba', function () {
    ($this->wantsToPay)([['T40N', 1]]);
    ($this->wantsToPay)([['T40N', 3]], says: 'Mejor que sean 3');

    $asked = ($this->in)(fn () => TeamQuestion::query()->orderBy('id')->get()->map(fn (TeamQuestion $q) => [$q->status, $q->proposal['values']['amount']])->all());
    expect($asked)->toBe([['canceled', '189900.00'], ['pending', '569700.00']]);
});

it('lo que se cobra cabe siempre donde la persona lo lee al pagar, con la talla y cuántos son', function () {
    $long = 'Tenis para correr en montaña con suela de alta tracción y refuerzo lateral';
    $site = $this->fileShop($this->ws, $this->owner, [FeedFiles::item('1', $long, '200000 COP', ['item_group_id' => 'G', 'color' => 'Azul petróleo', 'size' => '42']),
        FeedFiles::item('3', $long, '200000 COP', ['item_group_id' => 'G', 'color' => 'Azul petróleo', 'size' => '43']), FeedFiles::item('2', 'Medias', '20000 COP')], 'montana.com');
    $this->site = $site;
    $concept = fn (array $products): string => ($this->trial)($products)['summary'];

    expect($concept([['product_id' => '1', 'quantity' => 2]]))->toContain('… (42, Azul petróleo) × 2')
        ->and($concept([['product_id' => '1', 'quantity' => 2], ['product_id' => '2', 'quantity' => 1]]))->toContain('… (42, Azul petróleo) × 2 y 1 producto más');
});

it('un catálogo de hace días no impide dejar el cobro listo: quien lo revisa ve de cuándo es', function () {
    $this->fileFrom($this->site, CarbonImmutable::parse('2026-12-19 06:10', 'America/Bogota'));
    ($this->wantsToPay)([['T40N', 1]], 'Serían $189.900 según el último precio que tengo. Lo confirmo con el equipo y te cuento por aquí.');

    expect(array_column($this->question()->proposal['fields'], 'text', 'key')['catalog'])->toContain('Visto en la tienda el sábado 19 de diciembre');
});
