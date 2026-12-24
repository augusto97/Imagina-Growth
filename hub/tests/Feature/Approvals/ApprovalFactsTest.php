<?php

use App\Domain\Approvals\Actions\RequestApproval;
use App\Domain\Approvals\Facts\CampaignFacts;
use App\Domain\Approvals\Facts\SeenCopy;
use App\Domain\Approvals\Facts\SeenWords;
use App\Domain\Campaigns\Models\Campaign;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Approvals\ApprovalFixtures;
use Tests\Feature\Campaigns\PaceFixtures;

/*
 * Lo que cuenta para aprobar una campaña (0.94.0) incluye lo que trae la 0.93.0: el ritmo por tandas y el cupón solo para quien lo necesita.
 * Quien aprueba ve las dos cosas, y cambiarlas pide otra aprobación.
 */

uses(ApprovalFixtures::class, PaceFixtures::class);

beforeEach(function () {
    $this->approvalWorld();
});

/** La campaña como la deja la 0.93.0, con las dos columnas que esa versión agrega. */
function apqWith(Campaign $campaign, array $extra): Campaign
{
    return $campaign->newFromBuilder(array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $extra) + $campaign->refresh()->getAttributes());
}

it('el ritmo por tandas se ve y cuenta; con cuántos chats se detiene es cosa del equipo', function () {
    $campaign = $this->apqCampaign();
    $this->inWs(function () use ($campaign) {
        $pace = ['size' => 50, 'every' => 10, 'hours' => ['from' => '09:00', 'to' => '17:30'], 'pause_at' => 30, 'resume_at' => 20];
        $paced = apqWith($campaign, ['pace' => $pace]);
        $facts = CampaignFacts::of($paced);
        $notes = function (array $change) use ($campaign, $pace): array {
            $c = apqWith($campaign, ['pace' => $change + $pace]);

            return str_replace("\u{00A0}", ' ', collect(SeenWords::facts(app(SeenCopy::class)->handle($this->ws, $c, CampaignFacts::of($c))))->firstWhere('key', 'when')['notes']);
        };

        expect($facts->changedFrom(CampaignFacts::of($campaign)->parts))->toBe(['when'])
            ->and(CampaignFacts::of(apqWith($campaign, ['pace' => ['pause_at' => 45, 'resume_at' => 30] + $pace]))->parts)->toBe($facts->parts)
            ->and(CampaignFacts::of(apqWith($campaign, ['pace' => ['every' => 60] + $pace]))->changedFrom($facts->parts))->toBe(['when'])
            ->and($notes([]))->toBe(['Sale por tandas: 50 personas cada 10 minutos, entre las 9:00 a. m. y las 5:30 p. m.'])
            ->and($notes(['every' => 60, 'hours' => 'legal']))->toBe(['Sale por tandas: 50 personas cada hora.'])
            ->and($notes(['every' => 240, 'hours' => 'legal']))->toBe(['Sale por tandas: 50 personas cada 4 horas.'])
            ->and($notes(['every' => 1440, 'hours' => 'team']))->toBe(['Sale por tandas: 50 personas cada día, en el horario de atención del equipo.']);
    });
});

it('por tandas también se ve cuándo termina, con la misma cuenta que ve el equipo', function () {
    $crowd = $this->crowd(300, channel: 'email');
    $notes = function (array $patch) use ($crowd): array {
        $item = $this->apqAsk([$this->readyCampaign([$crowd], $patch, 'email')])->items->first();

        return str_replace("\u{00A0}", ' ', collect(SeenWords::facts($item->seen))->firstWhere('key', 'when')['notes']);
    };
    $dated = ['send_mode' => 'scheduled', 'send_at' => '2026-11-26T15:00:00Z'];

    expect($notes($dated + ['pace' => ['size' => 50, 'every' => 10, 'hours' => 'legal']]))->toBe(['Sale por tandas: 50 personas cada 10 minutos.', 'Termina más o menos el jueves 26 de noviembre a las 10:50 a. m.'])
        // Con hora límite, quienes no alcanzan ya no están en la cuenta de personas.
        ->and($notes($dated + ['pace' => ['size' => 50, 'every' => 10, 'hours' => 'legal'], 'send_until' => '2026-11-26T15:25:00Z']))
        ->toBe(['Sale por tandas: 50 personas cada 10 minutos.', 'Termina más o menos el jueves 26 de noviembre a las 10:20 a. m.', 'No le llega a nadie después del jueves 26 de noviembre a las 10:25 a. m.'])
        // Caben todas en una sola tanda: no hay nada que decir.
        ->and($notes($dated + ['pace' => ['size' => 500, 'every' => 10, 'hours' => 'legal']]))->toBe(['Sale por tandas: 500 personas cada 10 minutos.'])
        // Sin fecha depende de cuándo la aprueben: se dice cuánto tarda.
        ->and($notes(['send_mode' => 'now', 'pace' => ['size' => 100, 'every' => 1440, 'hours' => 'legal']]))->toBe(['Sale por tandas: 100 personas cada día.', 'Termina de salir en unos 3 días.']);
});

it('con el cupón solo para quien lo necesita, quien aprueba ve también el mensaje sin cupón', function () {
    $campaign = $this->apqCampaign(patch: ['coupon' => ['kind' => 'percent', 'amount' => '15', 'expires_in_days' => 7]]);
    $plain = substr($this->template('email', 'Sin cupón'), 4);
    DB::table('templates')->where('id', $plain)->update(['campaign_id' => $campaign->id, 'subject' => 'Llegaron las novedades', 'body_html' => '<p>Míralas en la tienda</p>']);
    $this->inWs(function () use ($campaign, $plain) {
        $need = ['share' => 50, 'min_orders' => 2, 'days' => 180, 'template_id' => $plain];
        $split = apqWith($campaign, ['coupon_need' => $need]);
        $facts = CampaignFacts::of($split);
        $seen = app(SeenCopy::class)->handle($this->ws, $split, $facts);

        expect($facts->changedFrom(CampaignFacts::of($campaign)->parts))->toBe(['message', 'subject', 'coupon'])
            ->and(array_column($seen['versions'], 'key'))->toBe(['A', 'plain'])
            ->and($seen['versions'][1]['message']['subject'])->toBe('Llegaron las novedades')
            ->and($seen['test'])->toBeNull()
            ->and(SeenWords::version($seen, 'A'))->toBe('Con cupón')
            ->and(SeenWords::version($seen, 'plain'))->toBe('Sin cupón')
            ->and(collect(SeenWords::facts($seen))->firstWhere('key', 'coupon')['notes'])->toContain('Quienes suelen comprar sin descuento reciben el mensaje sin cupón.')
            // Que esperen a Meta o salgan ya no cambia lo que dice el mensaje.
            ->and(CampaignFacts::of(apqWith($campaign, ['coupon_need' => $need + ['later' => true, 'wait' => ['since' => 'x']]]))->parts)->toBe($facts->parts);

        DB::table('templates')->where('id', $plain)->update(['body_html' => '<p>Otra cosa</p>']);
        expect(CampaignFacts::of($split)->changedFrom($facts->parts))->toBe(['message']);
    });
});

it('el mensaje sin cupón también se manda a Meta antes de pedir la aprobación', function () {
    $this->connectedSite($this->ws);
    $campaign = $this->apqCampaign(patch: ['coupon' => ['kind' => 'percent', 'amount' => '15', 'expires_in_days' => 7]], channel: 'whatsapp');
    $this->apqMeta($campaign, 'Hola {{1}}, esto es para ti: {{2}}');
    DB::table('templates')->where('campaign_id', $campaign->id)->update(['variables' => json_encode(['body' => ['1' => '{{ contacto.nombre }}', '2' => '{{ cupon.codigo }}']]), 'body_text' => 'Hola {{ contacto.nombre }}, esto es para ti: {{ cupon.codigo }}']);
    $plain = substr($this->template('whatsapp', 'Sin cupón'), 4);
    $meta = DB::table('templates')->where('campaign_id', $campaign->id)->first();
    DB::table('templates')->where('id', $plain)->update(['campaign_id' => $campaign->id, 'wa_template_id' => $meta->wa_template_id, 'variables' => str_replace('cupon.codigo', 'tienda.nombre', $meta->variables), 'wa_compose' => $meta->wa_compose, 'body_text' => str_replace('cupon.codigo', 'tienda.nombre', $meta->body_text)]);
    $problem = fn (): ?string => $this->inWs(fn () => RequestApproval::problem($this->ws, apqWith($campaign, ['coupon_need' => ['share' => 50, 'min_orders' => 2, 'days' => 180, 'template_id' => $plain]])));

    expect($problem())->toBeNull();
    DB::table('templates')->where('id', $plain)->update(['body_text' => 'Otra cosa que Meta no ha visto']);
    expect($problem())->toContain('todavía no lo mandas a Meta');
});

it('al actualizar la app, algo que antes no se guardaba no tumba lo que ya se aprobó', function () {
    $campaign = $this->apqCampaign();
    $this->inWs(function () use ($campaign) {
        $facts = CampaignFacts::of($campaign);
        expect($facts->changedFrom(array_diff_key($facts->parts, ['coupon' => true])))->toBe([])
            ->and($facts->changedFrom(['coupon' => 'otra'] + $facts->parts))->toBe(['coupon'])
            // Una copia vacía no es de una versión de antes: nada de lo que hay se aprobó.
            ->and($facts->changedFrom([]))->toBe(array_keys($facts->parts));
    });
});

it('una prueba con dos versiones las nombra por su letra, y una sola no lleva nombre', function () {
    $seen = fn (array $keys): array => ['versions' => array_map(fn (string $k): array => ['key' => $k, 'weight' => 1, 'message' => []], $keys)];
    expect(SeenWords::version($seen(['A']), 'A'))->toBeNull()
        ->and(SeenWords::version($seen(['A', 'B']), 'B'))->toBe('Versión B')
        ->and(SeenWords::version($seen(['A', 'B', 'plain']), 'A'))->toBe('Versión A, con cupón');
});
