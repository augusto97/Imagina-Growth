<?php

use App\Domain\Commerce\Support\DiscountText;
use App\Domain\Identity\SiteToken;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Loyalty\Contracts\LoyaltyLedger;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Loyalty\Support\MoneyText;
use App\Domain\Loyalty\Support\PointsName;
use App\Domain\Loyalty\Support\ProgramExplainer;
use App\Domain\Referrals\Models\ReferralProgram;
use App\Domain\Referrals\Support\MoneyLabel;
use App\Domain\Referrals\Support\ProgramSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * «1 punto» y no «1 Puntos», y el dinero igual en el servidor y en la pantalla (0.59.0, modulos.md M13). Los casos
 * del singular y del dinero son los mismos de la SPA (tests/fixtures/loyalty/singular.json y
 * tests/fixtures/money/cases.json).
 */

/** @return list<array<int, string>> */
function pointsNameCases(string $file): array
{
    return json_decode((string) file_get_contents(base_path('tests/fixtures/'.$file)), true, flags: JSON_THROW_ON_ERROR)['cases'];
}

it('sugiere el singular del nombre con los casos compartidos con la SPA', function () {
    foreach (pointsNameCases('loyalty/singular.json') as [$plural, $singular]) {
        expect(PointsName::suggest($plural))->toBe($singular, "«{$plural}»");
    }
});

it('usa el singular solo con 1 o −1 y el propio del negocio antes que el sugerido', function () {
    $program = new LoyaltyProgram(['currency_name' => 'Estrellas']);
    expect(PointsName::of($program, 1))->toBe('Estrella')
        ->and(PointsName::of($program, -1))->toBe('Estrella')
        ->and(PointsName::of($program, 0))->toBe('Estrellas')
        ->and(PointsName::of($program, 2))->toBe('Estrellas')
        ->and(PointsName::of($program, 1250))->toBe('Estrellas');

    $program->currency_singular = '  Estrellita ';
    expect(PointsName::of($program, 1))->toBe('Estrellita');
    $program->currency_singular = '';
    expect(PointsName::singular($program))->toBe('Estrella');
});

it('la recompensa de quien refiere dice «1 punto» y no «1 puntos»', function () {
    $workspace = new Workspace(['currency' => 'COP', 'locale' => 'es-CO']);
    $label = fn (int $points) => (new ProgramSettings(new ReferralProgram(['friend_reward' => [], 'referrer_reward' => ['type' => 'points', 'points' => $points], 'rules' => []]), $workspace))->referrerRewardLabel();

    expect($label(1))->toBe('1 punto')
        ->and($label(500))->toBe('500 puntos')
        ->and($label(1500))->toBe('1.500 puntos');
});

it('el cupón de quien refiere va en minúscula porque se lee dentro de una frase (0.61.0)', function () {
    $workspace = new Workspace(['currency' => 'COP', 'locale' => 'es-CO']);
    $settings = new ProgramSettings(new ReferralProgram(['friend_reward' => [], 'referrer_reward' => ['type' => 'coupon', 'coupon_kind' => 'percent', 'amount' => '15.00'], 'rules' => []]), $workspace);

    // «Tu amigo recibe 10% en su primera compra y tú ganas un cupón de 15%».
    expect($settings->referrerRewardLabel())->toBe('un cupón de 15%');
});

it('el dinero de los textos del programa es el mismo de la SPA en COP, MXN y USD', function () {
    foreach (pointsNameCases('money/cases.json') as [$amount, $currency, $locale, $text]) {
        expect(MoneyText::format($amount, $currency, $locale))->toBe($text, "{$amount} {$currency} {$locale}")
            ->and(MoneyLabel::format($amount, $currency, $locale))->toBe($text);
    }
    expect(MoneyText::format('20000', 'COP'))->toBe('$20.000')
        ->and(MoneyText::format('1234.5', 'COP'))->toBe('$1.235')          // los medios hacia arriba, como el navegador
        ->and(MoneyText::format('-5000', 'COP'))->toBe('-$5.000')
        ->and(MoneyText::format('20000', 'VES', 'es-VE'))->toBe('Bs.S 20.000')
        ->and(MoneyText::format(null, 'COP'))->toBe('$0')
        ->and(DiscountText::describe('coupon_fixed', '10000', 'COP', 'es-CO'))->toBe('$10.000 de descuento');
});

describe('en las pantallas y respuestas públicas', function () {
    beforeEach(function () {
        $this->useIngestInfrastructure();
        $this->owner = $this->userWith2fa();
        $this->ws = $this->workspaceFor($this->owner);
        [$this->site, $this->secret] = $this->connectedSite($this->ws);
        loyaltyFakeSite();
        // Todas las reglas en 1: así cualquier «1 Puntos» saldría a la vista.
        $this->program = loyaltyProgram($this->ws, ['currency_name' => 'Puntos', 'earn_rules' => ['per_amount' => ['points' => 1, 'amount' => '1000'], 'signup' => 1, 'birthday' => 1, 'review' => 1, 'review_media' => 1, 'profile' => 1]]);
        app(CurrentWorkspace::class)->run($this->ws, function () {
            LoyaltyTier::query()->create(['program_id' => $this->program->id, 'name' => 'Plata', 'rank' => 1, 'threshold_type' => 'points_12m', 'threshold' => '1', 'benefits' => []]);
        });
        loyaltyReward($this->ws, $this->program, ['name' => 'Sticker', 'points_cost' => 1]);
        $this->token = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);
    });

    it('«Cómo ganar», la página del programa, /me y /points dicen «1 Punto»', function () {
        $key = $this->site->public_key;
        $me = $this->getJson("/p/{$key}/me?token={$this->token}", ['Origin' => 'https://tienda.co'])->assertOk();
        $program = $this->getJson("/p/{$key}/program")->assertOk();
        $points = $this->getJson("/p/{$key}/points?price=1000")->assertOk();

        expect($me->json('points.currency_singular'))->toBe('Punto')
            ->and($me->json('program.currency_singular'))->toBe('Punto')
            ->and($me->json('ways_to_earn'))->toContain('Gana 1 Punto por cada $1.000 en tus compras.', 'Crea tu cuenta: 1 Punto.')
            ->and($program->json('currency_singular'))->toBe('Punto')
            ->and($points->json())->toBe(['points' => 1, 'label' => 'Gana 1 Punto']);
        $items = collect($program->json('explainer.sections'))->pluck('items')->flatten()->all();
        expect($items)->toContain('1 Punto → Sticker', 'Plata: desde 1 Punto ganados en 12 meses.');

        foreach ([$me->getContent(), $program->getContent(), $points->getContent()] as $body) {
            expect($body)->not->toContain('1 Puntos')->not->toMatch('/\$\s\d/');
        }
    });

    it('con 2 o más, el plural; el singular propio del negocio gana', function () {
        app(CurrentWorkspace::class)->run($this->ws, fn () => LoyaltyProgram::query()->update(['currency_singular' => 'Puntico']));
        $explainer = app(CurrentWorkspace::class)->run($this->ws, function () {
            $p = LoyaltyProgram::query()->firstOrFail();
            $p->earn_rules = ['per_amount' => ['points' => 2, 'amount' => '1000'], 'signup' => 1];

            return ProgramExplainer::earn($p, $this->ws);
        });
        expect($explainer)->toContain('Gana 2 Puntos por cada $1.000 en tus compras.', 'Crea tu cuenta: 1 Puntico.');
    });

    it('el saldo que lee el agente dice «1 Punto» con un punto y «Puntos» con más', function () {
        $contact = loyaltyContact($this->ws);
        $balance = fn () => loyaltyIn($this->ws, function () use ($contact) {
            $run = new AgentRun($this->ws, AgentSettings::current($this->ws->id), $this->site, null, $contact, true);
            $tools = collect(app(AgentToolbox::class)->for($run))->keyBy('name')->all();

            return ($tools['get_loyalty_balance']->handler)([]);
        });

        loyaltyIn($this->ws, fn () => app(LoyaltyLedger::class)->earnPoints($contact->id, 1, 'manual', 'pn:agent:1'));
        expect($balance())->toMatchArray(['available' => true, 'points' => 1, 'points_name' => 'Punto']);

        loyaltyIn($this->ws, fn () => app(LoyaltyLedger::class)->earnPoints($contact->id, 4, 'manual', 'pn:agent:2'));
        expect($balance())->toMatchArray(['points' => 5, 'points_name' => 'Puntos']);
    });

    it('el panel guarda el singular, lo valida y lo devuelve con la sugerencia', function () {
        $base = "/api/w/{$this->ws->publicId()}/loyalty";
        $payload = loyaltyProgramPayloadFor('Estrellas');
        $res = $this->actingAs($this->owner)->putJson("{$base}/program", $payload)->assertOk();
        expect($res->json('program.currency_singular'))->toBeNull()
            ->and($res->json('program.currency_singular_suggested'))->toBe('Estrella')
            ->and($res->json('explainer.sections.0.items.0'))->toBe('Gana 1 Estrella por cada $1.000 en tus compras.');

        $res = $this->actingAs($this->owner)->putJson("{$base}/program", $payload + ['currency_singular' => '  Estrellita  '])->assertOk();
        expect($res->json('program.currency_singular'))->toBe('Estrellita')
            ->and($res->json('explainer.sections.0.items.0'))->toBe('Gana 1 Estrellita por cada $1.000 en tus compras.');
        expect(DB::table('audit_logs')->where('action', 'loyalty.program_saved')->latest('id')->value('changes'))->toContain('Estrellita');

        // Vacío vuelve al sugerido; más de 60 letras no se guarda.
        $this->actingAs($this->owner)->putJson("{$base}/program", $payload + ['currency_singular' => ' '])->assertOk()->assertJsonPath('program.currency_singular', null);
        $this->actingAs($this->owner)->putJson("{$base}/program", $payload + ['currency_singular' => str_repeat('a', 61)])->assertStatus(422)->assertJsonValidationErrors('currency_singular');

        $contact = loyaltyContact($this->ws);
        $this->actingAs($this->owner)->getJson("{$base}/contacts/{$contact->publicId()}")->assertOk()->assertJsonPath('program.currency_singular', 'Estrella');
    });
});

/** @return array<string, mixed> */
function loyaltyProgramPayloadFor(string $name): array
{
    return [
        'status' => 'active', 'currency_name' => $name, 'pending_days' => 0,
        'earn_rules' => ['per_amount' => ['points' => 1, 'amount' => '1000'], 'basis' => 'without_shipping', 'category_multipliers' => [], 'campaigns' => []],
        'redeem_rules' => ['min_points' => 0, 'coupon_expiry_days' => 30],
        'expiry_policy' => ['months' => 12, 'warning_days' => 15],
        'wallet_rules' => ['cashback_pct' => 0],
    ];
}
