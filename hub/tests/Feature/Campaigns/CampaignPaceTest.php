<?php

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\FirstBatch;
use App\Domain\Campaigns\Pace\Pace;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Campaigns\PaceFixtures;

/*
 * Las campañas al ritmo del equipo (0.93.0, docs/diseno/reglas-y-ritmo.md §5): por tandas, con la espera por los chats, la primera tanda como
 * prueba, la hora límite y «Seguir ya». Nadie la recibe dos veces ni se queda sin recibirla, y sin ritmo sale como siempre.
 */
uses(CampaignFixtures::class, PaceFixtures::class);

const PACE_50 = ['size' => 50, 'every' => 10, 'hours' => 'legal', 'pause_at' => 30, 'resume_at' => 20];

beforeEach(function () {
    $this->campaignWorkspace();
    $this->fakePacer();
    $this->at('2026-11-24 09:00:00'); // martes
    Queue::fake([DeliverTeamNotice::class]);
});

/** @return list<string> los avisos al equipo de ese tipo */
function paceNotices(string $kind): array
{
    return Queue::pushed(DeliverTeamNotice::class)->filter(fn (DeliverTeamNotice $j) => $j->notice['kind'] === $kind)->map(fn (DeliverTeamNotice $j) => (string) $j->notice['body'])->values()->all();
}

describe('las tandas', function () {
    it('1.200 personas en tandas de 50, con cinco pausas por los chats: todas la reciben una sola vez', function () {
        $campaign = $this->paced($this->crowd(1200), PACE_50);
        $this->tick();
        expect($this->sentTo($campaign))->toBe(50);
        $pauses = 0;
        // 24 tandas, una cada 10 minutos desde las 9:00: sin esperas, la última sale a las 12:50.
        for ($minute = 1; $minute <= 480 && $campaign->refresh()->status === Campaign::SENDING; $minute++) {
            $this->travel(1)->minutes();
            if ($minute % 35 === 0 && $pauses < 5) {
                $this->chatsWaiting(34);
                $before = $this->sentTo($campaign);
                foreach (range(1, 12) as $_) {
                    $this->tick();
                    $this->travel(1)->minutes();
                }
                // 25 todavía son muchos para seguir: con un solo número prendería y apagaría.
                $this->chatsWaiting(25);
                $this->tick();
                expect($this->sentTo($campaign))->toBe($before)->and($campaign->refresh()->pace_state['waiting']['chats'])->toBe(25);
                $this->chatsWaiting(20);
                $pauses++;
            }
            $this->tick();
        }
        expect($campaign->status)->toBe('sent')->and($this->recipients($campaign))->toBe(['sent' => 1200])
            ->and($this->sentTo($campaign))->toBe(1200)
            ->and($campaign->pace_state['pauses']['count'])->toBe(5)
            ->and(count(array_unique(array_map(fn (OutboundMessage $m) => $m->contactId, $this->pacer->sent))))->toBe(1200);
        // Ninguna tanda pasó de 50.
        $perBatch = DB::table('messages')->where('campaign_id', $campaign->id)->groupBy('created_at')->selectRaw('COUNT(*) AS n')->pluck('n');
        expect($perBatch->max())->toBe(50)->and($perBatch)->toHaveCount(24);
        // Un solo aviso por los chats aunque se detuvo cinco veces: no hay nada que hacer.
        expect(paceNotices('campaign.pace_waiting'))->toHaveCount(1)
            ->and(paceNotices('campaign.pace_waiting')[0])->toContain('34 chats esperan respuesta')->toContain('cuando queden 20');
    });

    it('la hora en que termina es la que se dijo antes de mandarla', function () {
        $group = $this->crowd(230);
        $campaign = $this->readyCampaign([$group], ['pace' => ['size' => 50, 'every' => 10, 'hours' => 'legal']]);
        $review = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance');
        $said = $this->paceOf($campaign)['status'];
        expect($review['will_receive'])->toBe(230)->and($review)->not->toHaveKey('waves')
            ->and($said['state'])->toBe('not_started')->and($said['forecast'])->toMatchArray(['people' => 230, 'estimated' => false, 'batches' => 5, 'left_out' => 0])
            ->and($said['forecast']['ends_at'])->toBe(self::bogota('2026-11-24 09:40:00')->utc()->toIso8601String());
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        $this->tick();
        // A mitad de camino dice la misma hora.
        $this->minutes(15);
        $live = $this->paceOf($campaign)['status'];
        expect($live)->toMatchArray(['state' => 'between', 'batch' => ['n' => 2, 'sent' => 50, 'at' => self::bogota('2026-11-24 09:10:00')->utc()->toIso8601String()]])
            ->and($live['next_at'])->toBe(self::bogota('2026-11-24 09:20:00')->utc()->toIso8601String())
            ->and($live['forecast']['ends_at'])->toBe($said['forecast']['ends_at'])->and($live['forecast']['people'])->toBe(130);
        $this->minutes(25);
        expect($campaign->refresh()->status)->toBe('sent')->and($campaign->finished_at?->toIso8601String())->toBe($said['forecast']['ends_at']);
    });

    it('sin ritmo sale de una vez, como siempre, aunque haya cien chats esperando', function () {
        $this->chatsWaiting(100);
        $campaign = $this->paced($this->crowd(700), null);
        $this->tick();
        expect($campaign->refresh()->status)->toBe('sent')->and($this->sentTo($campaign))->toBe(700)->and($campaign->pace)->toBeNull()->and($campaign->pace_state)->toBeNull()
            ->and($this->paceOf($campaign)['status'])->toBeNull();
    });

    it('un trabajo que se muere después de mandar y antes de anotarlo no le manda dos veces a nadie ni agranda la tanda', function () {
        // Salieron 12 y el proceso murió: los mensajes existen y la lista dice que siguen pendientes.
        $n = 0;
        $this->pacer->answer = function () use (&$n) {
            if ($n++ >= 12) {
                throw new Error('se cayó el proceso');
            }

            return null;
        };
        $campaign = $this->paced($this->crowd(60), ['size' => 20, 'every' => 10, 'hours' => 'legal']);
        DB::table('campaign_recipients')->where('campaign_id', $campaign->id)->update(['status' => 'pending', 'message_id' => null, 'attempts' => 0, 'reason' => null, 'scheduled_for' => now()->subMinute()]);
        expect($this->sentTo($campaign))->toBe(12);
        $this->pacer->answer = null;
        $this->minutes(1);
        expect($this->sentTo($campaign))->toBe(20);
        $this->minutes(8);
        expect($this->sentTo($campaign))->toBe(20);
        $this->minutes(30);
        expect($campaign->refresh()->status)->toBe('sent')->and($this->recipients($campaign))->toBe(['sent' => 60])->and($this->sentTo($campaign))->toBe(60);
    });

    it('dos procesos a la vez no abren dos tandas', function () {
        $campaign = $this->paced($this->crowd(80), ['size' => 20, 'every' => 10, 'hours' => 'legal']);
        $this->travel(10)->minutes();
        $this->inWs(function () use ($campaign) {
            // Sin el candado del trabajo: los dos leyeron la campaña antes de que se abriera la segunda.
            [$a, $b] = [Campaign::query()->findOrFail($campaign->id), Campaign::query()->findOrFail($campaign->id)];
            app(CampaignSender::class)->sendDue($this->ws, $a);
            app(CampaignSender::class)->sendDue($this->ws, $b);
        });
        expect($this->sentTo($campaign))->toBe(40)->and($campaign->refresh()->pace_state['batch']['n'])->toBe(2);
    });

    it('a quien no se le puede escribir no gasta el lugar de otra persona en la tanda', function () {
        $group = $this->crowd(40);
        $n = 0;
        $this->pacer->answer = function () use (&$n) {
            return $n++ % 2 === 0 ? DispatchResult::denied('no_consent') : null;
        };
        $campaign = $this->paced($group, ['size' => 10, 'every' => 10, 'hours' => 'legal']);
        $this->tick();
        expect($this->sentTo($campaign))->toBe(10)->and($this->recipients($campaign))->toMatchArray(['denied:no_consent' => 10, 'pending' => 20]);
    });
});

describe('las pausas', function () {
    it('espera por los chats, y si además se cae el canal dice las dos cosas; arreglar una no salta la otra', function () {
        $campaign = $this->paced($this->crowd(100), ['size' => 20, 'every' => 5, 'hours' => 'legal', 'pause_at' => 10, 'resume_at' => 5]);
        $this->tick();
        $this->chatsWaiting(12);
        $this->minutes(6);
        expect($this->paceOf($campaign)['status'])->toMatchArray(['state' => 'chats', 'chats' => 12])
            ->and($this->sentTo($campaign))->toBe(20)->and($campaign->refresh()->status)->toBe('sending');
        $account = $this->inWs(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
        $account->forceFill(['problem' => ChannelFault::AUTH])->save();
        $this->minutes(1);
        $page = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->json();
        expect($campaign->refresh()->status)->toBe('paused')->and($page['hold']['reason'])->toBe('channel_problem')
            ->and($this->paceOf($campaign)['status'])->toMatchArray(['state' => 'paused', 'waiting' => ['since' => $campaign->pace_state['waiting']['since'], 'chats' => 12]]);
        // Bajan los chats: sigue detenida por el canal.
        $this->chatsWaiting(2);
        $this->minutes(2);
        expect($campaign->refresh()->status)->toBe('paused');
        // Vuelve el canal pero otra vez hay chats: sigue esperando por ellos, sin «pausa».
        $this->chatsWaiting(15);
        $account->refresh()->forceFill(['problem' => null])->save();
        $this->minutes(2);
        expect($campaign->refresh()->status)->toBe('sending')->and($this->sentTo($campaign))->toBe(20)->and($this->paceOf($campaign)['status']['state'])->toBe('chats');
        $this->chatsWaiting(5);
        $this->minutes(20);
        expect($campaign->refresh()->status)->toBe('sent')->and($this->sentTo($campaign))->toBe(100);
    });

    it('«Seguir ya» sigue aunque haya chats, y se pueden volver a cuidar', function () {
        $this->chatsWaiting(40);
        $campaign = $this->paced($this->crowd(100), ['size' => 20, 'every' => 5, 'hours' => 'legal', 'pause_at' => 10, 'resume_at' => 5]);
        $this->tick();
        expect($this->sentTo($campaign))->toBe(0);
        $url = $this->api("/{$campaign->publicId()}/pace/chats");
        $this->actingAs($this->owner)->postJson($url, ['ignore' => true])->assertOk()->assertJsonPath('status.ignoring', true);
        $this->minutes(6);
        expect($this->sentTo($campaign))->toBe(40);
        $this->postJson($url, ['ignore' => false])->assertOk()->assertJsonPath('status.ignoring', false);
        $this->minutes(6);
        expect($this->sentTo($campaign))->toBe(40)->and($this->paceOf($campaign)['status']['state'])->toBe('chats');
        expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->whereIn('action', ['campaign.pace_ignored_chats', 'campaign.pace_watched_chats'])->orderBy('id')->pluck('action')->all())
            ->toBe(['campaign.pace_ignored_chats', 'campaign.pace_watched_chats']);
    });

    it('el ritmo se cambia a mitad de camino sin volver a aprobarla, y quitarlo manda lo que falta', function () {
        $campaign = $this->paced($this->crowd(300), PACE_50);
        $this->tick();
        expect($this->sentTo($campaign))->toBe(50);
        $url = $this->api("/{$campaign->publicId()}/pace");
        // De 50 a 80 con la tanda abierta: salen las 30 que faltan de una vez.
        $this->actingAs($this->owner)->patchJson($url, ['pace' => ['size' => 80, 'every' => 10, 'hours' => 'legal', 'pause_at' => 30]])->assertOk()
            ->assertJsonPath('campaign.pace.size', 80)->assertJsonPath('campaign.pace.resume_at', 20)->assertJsonPath('campaign.status', 'sending');
        $this->minutes(1);
        expect($this->sentTo($campaign))->toBe(80);
        $this->patchJson($url, ['pace' => null])->assertOk()->assertJsonPath('campaign.pace', null)->assertJsonPath('status', null);
        $this->minutes(1);
        expect($campaign->refresh()->status)->toBe('sent')->and($this->sentTo($campaign))->toBe(300);
        $this->patchJson($url, ['pace' => PACE_50])->assertUnprocessable()->assertJsonValidationErrors('status');
    });
});

describe('el reloj', function () {
    it('con el horario del equipo para al cierre, a mitad de una tanda, y sigue cuando abre', function () {
        $this->ws->forceFill(['settings' => ['business_hours' => ['mon' => '08:00-18:00', 'tue' => '08:00-09:12', 'wed' => '10:00-18:00', 'thu' => null, 'fri' => null, 'sat' => null, 'sun' => null, 'closed_holidays' => true]] + ($this->ws->settings ?? [])])->save();
        $campaign = $this->readyCampaign([$this->crowd(130)], ['pace' => ['size' => 50, 'every' => 10, 'hours' => 'team']]);
        $said = $this->paceOf($campaign)['status']['forecast'];
        expect($said)->toMatchArray(['because' => ['hours'], 'batches' => 3])->and($said['ends_at'])->toBe(self::bogota('2026-11-25 10:00:00')->utc()->toIso8601String());
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        $this->minutes(9);
        // A las 9:10 abre la segunda, pero solo alcanzan a salir 20 antes de que el proceso se corte.
        $n = 0;
        $this->pacer->answer = function () use (&$n) {
            return $n++ >= 20 ? DispatchResult::deferred(now()->toImmutable()->addMinutes(4), 'provider_cap') : null;
        };
        $this->minutes(1);
        expect($this->sentTo($campaign))->toBe(70);
        $this->pacer->answer = null;
        $this->minutes(15);
        // Las 30 que faltaban de esa tanda no salen fuera del horario.
        expect($this->sentTo($campaign))->toBe(70)->and($this->paceOf($campaign)['status'])->toMatchArray(['state' => 'hours', 'next_at' => self::bogota('2026-11-25 10:00:00')->utc()->toIso8601String()]);
        $this->at('2026-11-25 10:00:00')->tick();
        expect($this->sentTo($campaign))->toBe(120);
        $this->minutes(10);
        expect($campaign->refresh()->status)->toBe('sent')->and($this->sentTo($campaign))->toBe(130);
    });

    it('un festivo no cuenta: el 8 de diciembre no sale nadie y la cuenta ya lo sabía', function () {
        $this->at('2026-12-07 17:30:00'); // lunes
        $campaign = $this->readyCampaign([$this->crowd(400)], ['pace' => ['size' => 50, 'every' => 30, 'hours' => 'legal']]);
        $said = $this->paceOf($campaign)['status']['forecast'];
        // Lunes 17:30, 18:00 y 18:30; el martes es festivo; el miércoles desde las 7:00 salen las otras cinco.
        expect($said['ends_at'])->toBe(self::bogota('2026-12-09 09:00:00')->utc()->toIso8601String())
            ->and($said['closed_days'])->toBe([['date' => '2026-12-08', 'holiday' => 'Inmaculada Concepción']])
            ->and($said['days'])->toBe([['date' => '2026-12-07', 'people' => 150], ['date' => '2026-12-09', 'people' => 250]]);
    });

    it('programada para más adelante, no nombra los festivos de antes de su fecha', function () {
        $this->at('2026-12-04 10:00:00'); // viernes
        $campaign = $this->readyCampaign([$this->crowd(100)], ['pace' => ['size' => 50, 'every' => 30, 'hours' => 'legal'], 'send_mode' => 'scheduled', 'send_at' => self::bogota('2026-12-10 09:00:00')->utc()->toIso8601String()]);
        $said = $this->paceOf($campaign)['status']['forecast'];
        expect($said['starts_at'])->toBe(self::bogota('2026-12-10 09:00:00')->utc()->toIso8601String())->and($said['closed_days'])->toBe([]);
    });

    it('dos países: cada persona en su horario legal, y una sola hora de terminar', function () {
        $this->at('2026-11-24 18:40:00');
        $mexico = $this->crowd(30, 'MX', 'México');
        $colombia = $this->crowd(60, 'CO', 'Colombia');
        $campaign = $this->readyCampaign([$mexico, $colombia], ['pace' => ['size' => 20, 'every' => 10, 'hours' => 'legal']]);
        $said = $this->paceOf($campaign)['status']['forecast'];
        expect($said['people'])->toBe(90)->and($said['because'])->toContain('legal');
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        $this->tick();
        $guard = 0;
        while ($campaign->refresh()->status === Campaign::SENDING && $guard++ < 1200) {
            $this->minutes(1);
        }
        expect($this->sentTo($campaign))->toBe(90)->and($campaign->finished_at?->toIso8601String())->toBe($said['ends_at']);
        foreach (DB::table('messages as m')->join('contacts as c', 'c.id', '=', 'm.contact_id')->where('m.campaign_id', $campaign->id)->get(['c.country', 'm.created_at']) as $m) {
            $local = CarbonImmutable::parse($m->created_at, 'UTC')->setTimezone($m->country === 'MX' ? 'America/Mexico_City' : 'America/Bogota');
            expect((int) $local->format('Hi'))->toBeGreaterThanOrEqual($m->country === 'MX' ? 900 : 700)->toBeLessThan($m->country === 'MX' ? 2100 : 1900);
        }
    });

    it('un número con cupo de 250 al día: 225 y sigue cuando se cumplen 24 horas', function () {
        $this->inWs(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->update(['messaging_limit_tier' => 'TIER_250']));
        $campaign = $this->readyCampaign([$this->crowd(400)], ['pace' => ['size' => 75, 'every' => 10, 'hours' => 'legal']]);
        $said = $this->paceOf($campaign)['status']['forecast'];
        expect($said)->toMatchArray(['per_day' => 225, 'because' => ['limit']])->and($said['days'])->toBe([['date' => '2026-11-24', 'people' => 225], ['date' => '2026-11-25', 'people' => 175]]);
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        $this->minutes(60);
        expect($this->sentTo($campaign))->toBe(225)->and($this->paceOf($campaign)['status'])->toMatchArray(['state' => 'limit', 'next_at' => self::bogota('2026-11-25 09:00:00')->utc()->toIso8601String()]);
        $this->at('2026-11-25 08:59:00')->tick();
        expect($this->sentTo($campaign))->toBe(225);
        $this->minutes(22);
        expect($campaign->refresh()->status)->toBe('sent')->and($campaign->finished_at?->toIso8601String())->toBe($said['ends_at']);
    });

    it('si la oferta vence antes, la revisión dice cuántas no alcanzan y con cuántas por tanda sí; y al vencer se dice cuántas faltaron', function () {
        $until = self::bogota('2026-11-24 09:35:00');
        $campaign = $this->readyCampaign([$this->crowd(300)], ['pace' => ['size' => 50, 'every' => 10, 'hours' => 'legal'], 'send_until' => $until->toIso8601String()]);
        $review = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json();
        // 9:00, 9:10, 9:20 y 9:30: cuatro tandas.
        expect($review['compliance'])->toMatchArray(['audience' => 300, 'will_receive' => 200, 'will_send' => 200, 'excluded_total' => 100])
            ->and($review['compliance']['excluded'][0])->toMatchArray(['reason' => 'too_late', 'count' => 100])
            ->and($review['cost']['recipients'])->toBe(200);
        $status = $this->paceOf($campaign)['status'];
        expect($status['forecast'])->toMatchArray(['people' => 300, 'left_out' => 100, 'fits_with' => 75]);
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        $this->tick();
        $this->minutes(40);
        expect($this->recipients($campaign->refresh()))->toBe(['sent' => 200, 'skipped:too_late' => 100])->and($campaign->status)->toBe('sent')
            ->and($this->paceOf($campaign)['status'])->toMatchArray(['state' => 'done', 'left_out' => 100])
            ->and(paceNotices('campaign.pace_late'))->toBe(['«Black Friday VIP» llegó a su hora límite y a 100 personas no les alcanzó a salir.']);
    });

    it('con hora límite, un ritmo más rápido a mitad de camino vuelve a contar a quienes no alcanzaban', function () {
        $campaign = $this->paced($this->crowd(300), ['size' => 50, 'every' => 10, 'hours' => 'legal'], ['send_until' => self::bogota('2026-11-24 09:35:00')->toIso8601String()]);
        expect($campaign->compliance_check)->toMatchArray(['will_receive' => 200, 'excluded_total' => 100]);
        $this->minutes(10);
        $url = $this->api("/{$campaign->publicId()}/pace");
        // Quedan 200 y tres tandas más de 100: alcanzan todas.
        $faster = $this->actingAs($this->owner)->patchJson($url, ['pace' => ['size' => 100, 'every' => 10, 'hours' => 'legal']])->assertOk();
        expect($faster->json('status.left_out'))->toBe(0)->and($faster->json('campaign.compliance_check'))->toMatchArray(['will_receive' => 300, 'excluded_total' => 0]);
        // Más despacio: de las 200 que faltan salen 20 (las diez que ya caben en esta tanda, no) y las demás no alcanzan.
        $slower = $this->patchJson($url, ['pace' => ['size' => 60, 'every' => 20, 'hours' => 'legal']])->assertOk();
        $left = $slower->json('status.left_out');
        expect($left)->toBeGreaterThan(0)->and($slower->json('campaign.compliance_check.will_receive'))->toBe(300 - $left)
            ->and($slower->json('campaign.compliance_check.excluded.0'))->toMatchArray(['reason' => 'too_late', 'count' => $left]);
        $this->minutes(40);
        expect($this->recipients($campaign->refresh()))->toBe(['sent' => 300 - $left, 'skipped:too_late' => $left]);
    });

    it('un ritmo con el que tarda más de cuatro meses no se aprueba, y lo dice antes', function () {
        $campaign = $this->readyCampaign([$this->crowd(700)], ['pace' => ['size' => 5, 'every' => 1440, 'hours' => 'legal']]);
        expect($this->paceOf($campaign)['status']['forecast'])->toMatchArray(['too_long' => true, 'ends_at' => null]);
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertUnprocessable()->assertJsonValidationErrors('pace');
        expect($campaign->refresh()->status)->toBe('draft');
    });

    it('la lista también dice en qué va: entre tandas, por los chats o fuera del horario', function () {
        $campaign = $this->paced($this->crowd(200), ['size' => 20, 'every' => 30, 'hours' => ['from' => '08:00', 'to' => '10:00'], 'pause_at' => 10, 'resume_at' => 5]);
        $row = fn (): array => collect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data'))->firstWhere('id', $campaign->publicId())['progress'];
        $this->minutes(1);
        expect($row())->toMatchArray(['sent' => 20, 'total' => 200, 'reason' => 'pace', 'next_at' => self::bogota('2026-11-24 09:30:00')->utc()->toIso8601String()]);
        $this->chatsWaiting(11);
        $this->minutes(30);
        expect($row())->toMatchArray(['sent' => 20, 'reason' => 'chats', 'next_at' => null]);
        $this->at('2026-11-24 10:05:00')->tick();
        expect($row())->toMatchArray(['reason' => 'pace', 'next_at' => self::bogota('2026-11-25 08:00:00')->utc()->toIso8601String()])
            ->and($this->paceOf($campaign)['status']['state'])->toBe('hours');
    });

    it('con prueba A/B sale primero la muestra por tandas, espera y el resto recibe la versión elegida, también por tandas', function () {
        $group = $this->crowd(200);
        $campaign = $this->readyCampaign([$group], ['pace' => ['size' => 20, 'every' => 10, 'hours' => 'legal'],
            'variants' => [['key' => 'A', 'template_id' => $this->template('whatsapp', 'A')], ['key' => 'B', 'template_id' => $this->template('whatsapp', 'B')]],
            'ab_config' => ['sample_pct' => 30, 'metric' => 'clicks', 'wait_hours' => 2],
        ]);
        $said = $this->paceOf($campaign)['status']['forecast'];
        expect($said['because'])->toContain('ab');
        $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        $guard = 0;
        while ($campaign->refresh()->status === Campaign::SENDING && $guard++ < 600) {
            $this->minutes(1);
        }
        expect($this->recipients($campaign))->toBe(['sent' => 200])->and($campaign->winner_variant)->toBe('A');
        // El sorteo de la muestra no es exacto: la hora que se dijo queda a menos de tres tandas de la de verdad.
        expect(abs($campaign->finished_at->diffInMinutes(CarbonImmutable::parse($said['ends_at']))))->toBeLessThanOrEqual(30);
        $perMinute = DB::table('messages')->where('campaign_id', $campaign->id)->groupBy('created_at')->selectRaw('COUNT(*) AS n')->pluck('n');
        expect($perMinute->max())->toBe(20);
    });
});

describe('la primera tanda es una prueba', function () {
    it('lo que vendió de más cuenta los días de atribución desde que salió la última tanda', function () {
        $campaign = $this->paced($this->crowd(60), ['size' => 10, 'every' => 1440, 'hours' => 'legal'], ['holdout_pct' => 20]);
        foreach (range(1, 6) as $_) {
            $this->travel(1)->days();
            $this->tick();
        }
        expect($campaign->refresh()->status)->toBe('sent')->and($campaign->finished_at->diffInDays($campaign->started_at, true))->toBeGreaterThan(3.9);
        // Le llegó en la última tanda y compró cuatro días después: el sexto día o más desde que empezó.
        $last = DB::table('campaign_recipients')->where('campaign_id', $campaign->id)->where('status', 'sent')->orderByDesc('updated_at')->first();
        $at = $campaign->finished_at->copy()->addDays(4);
        DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => 'S1', 'external_id' => '1', 'contact_id' => $last->contact_id, 'status' => 'processing',
            'is_paid' => true, 'currency' => 'COP', 'total' => 50000, 'total_ws' => 50000, 'paid_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $this->travelTo($at->copy()->addHour());
        $uplift = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign->fresh()))['uplift'];
        expect($uplift['treatment']['converted'])->toBe(1)->and($uplift['complete'])->toBeFalse();
    });

    it('si a muchas no les llegó se detiene, avisa y espera a que alguien decida', function () {
        $this->pacer->status = 'failed';
        $campaign = $this->paced($this->crowd(120), ['size' => 30, 'every' => 10, 'hours' => 'legal']);
        $this->minutes(9);
        expect($campaign->refresh()->status)->toBe('sending');
        $this->minutes(1);
        $page = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->json();
        expect($campaign->refresh()->status)->toBe('paused')->and($page['hold'])->toMatchArray(['reason' => 'first_batch', 'auto' => false, 'ready' => false, 'message' => 'De las primeras 30 personas, a 30 no les llegó.'])
            ->and($this->sentTo($campaign))->toBe(30)
            ->and(paceNotices('campaign.held'))->toBe(['«Black Friday VIP»: De las primeras 30 personas, a 30 no les llegó. Los demás no la han recibido: decide si sigue.']);
        // Nunca sigue sola.
        $this->minutes(60);
        expect($campaign->refresh()->status)->toBe('paused')->and(paceNotices('campaign.held'))->toHaveCount(1);
        // Quien la mira dice que siga: no se le vuelve a preguntar.
        $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/resume"))->assertOk()->assertJsonPath('status', 'sending')->assertJsonPath('hold', null);
        $this->minutes(35);
        expect($campaign->refresh()->status)->toBe('sent')->and($this->sentTo($campaign))->toBe(120);
    });

    it('las bajas cuentan; con pocas personas o dos casos no se concluye nada, y el tope de Meta por persona no cuenta en contra', function () {
        $group = $this->crowd(80);
        $campaign = $this->paced($group, ['size' => 40, 'every' => 10, 'hours' => 'legal']);
        $this->tick();
        $leave = fn (int $n) => DB::table('contact_consents')->whereIn('contact_id', DB::table('messages')->where('campaign_id', $campaign->id)->orderBy('id')->limit($n)->pluck('contact_id'))
            ->update(['status' => 'revoked', 'revoked_at' => now()]);
        $leave(2);
        $this->pacer->status = 'failed';
        DB::table('messages')->where('campaign_id', $campaign->id)->orderByDesc('id')->limit(20)->update(['status' => 'failed', 'error_code' => '131049']);
        $problem = fn () => $this->inWs(fn () => FirstBatch::problem($campaign->refresh()));
        expect($problem())->toBeNull();
        $leave(3);
        expect($problem())->toMatchArray(['people' => 40, 'gone' => 3, 'undelivered' => 0, 'worst' => 'gone', 'message' => 'De las primeras 40 personas, 3 se dieron de baja o bloquearon tus promociones.']);
    });
});

describe('la propuesta', function () {
    it('sin historia parte de 50 cada 10 minutos y lo dice', function () {
        $campaign = $this->readyCampaign([$this->crowd(120)]);
        $data = $this->paceOf($campaign);
        expect($data)->toMatchArray(['pace' => null, 'status' => null, 'chats' => 0])
            ->and($data['proposal']['pace'])->toBe(['size' => 50, 'every' => 10, 'hours' => 'legal', 'pause_at' => 30, 'resume_at' => 20])
            ->and($data['proposal']['basis'])->toMatchArray(['reply_rate' => null, 'per_hour' => null])
            ->and($data['proposal']['forecast'])->toMatchArray(['people' => 120, 'batches' => 3, 'estimated' => true]);
    });

    it('con historia usa cuánta gente respondió y cuántos chats atiende el equipo en una hora', function () {
        // La campaña de hace una semana: 200 la recibieron y 20 respondieron.
        $group = $this->crowd(200);
        $this->at('2026-11-17 09:00:00');
        $old = $this->paced($group, null);
        $this->tick();
        $account = $this->inWs(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
        DB::table('messages')->where('campaign_id', $old->id)->update(['channel_account_id' => $account->id]);
        foreach (DB::table('messages')->where('campaign_id', $old->id)->limit(20)->pluck('contact_id') as $contact) {
            DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel_account_id' => $account->id, 'channel' => 'whatsapp',
                'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'created_at' => now()->addHour(), 'updated_at' => now()]);
        }
        // El equipo: doce horas de la semana pasada con doce chats distintos cada una.
        $this->chatsWaiting(12);
        $chats = DB::table('conversations')->where('workspace_id', $this->ws->id)->pluck('id');
        foreach (range(1, 12) as $h) {
            DB::table('conversation_events')->insert($chats->map(fn (string $id): array => ['workspace_id' => $this->ws->id, 'conversation_id' => $id, 'kind' => 'message', 'actor' => $this->owner->id, 'created_at' => now()->subHours($h * 3)])->all());
        }
        // Lo que contestó solo, en otras cuarenta horas, no dice cuánto atiende el equipo.
        foreach (range(1, 40) as $h) {
            DB::table('conversation_events')->insert(['workspace_id' => $this->ws->id, 'conversation_id' => $chats->first(), 'kind' => 'message', 'actor' => $h % 2 === 0 ? 'flow' : 'auto',
                'created_at' => now()->subHours(40 + $h)]);
        }
        $this->at('2026-11-24 09:00:00');
        $data = $this->paceOf($this->readyCampaign([$group]));
        // 10 % responde y el equipo atiende 12 chats por hora: con la mitad (6) caben 60 personas por hora, 10 cada 10 minutos.
        expect($data['proposal']['basis'])->toMatchArray(['campaigns' => 1, 'sent' => 200, 'replied' => 20, 'reply_rate' => 0.1, 'per_hour' => 12, 'to_people' => null, 'chats_per_hour' => 6])
            ->and($data['proposal']['pace'])->toBe(['size' => 10, 'every' => 10, 'hours' => 'legal', 'pause_at' => 10, 'resume_at' => 6])
            ->and($data['chats'])->toBe(12);
    });

    it('por correo propone tandas fijas, que no miran los chats', function () {
        $campaign = $this->readyCampaign([$this->crowd(50, 'CO', 'Correos', 'email')], [], 'email');
        expect($this->paceOf($campaign)['proposal']['pace'])->toMatchArray(['size' => 500, 'every' => 10, 'pause_at' => null, 'resume_at' => null]);
        $this->chatsWaiting(100);
        $paced = $this->paced($this->crowd(30, 'CO', 'Otros', 'email'), ['size' => 20, 'every' => 10, 'hours' => 'legal'], [], 'email');
        $this->tick();
        expect($this->sentTo($paced))->toBe(20)->and($this->paceOf($paced)['status'])->toMatchArray(['chats' => null, 'state' => 'between']);
    });
});

describe('guardarlo', function () {
    it('se guarda en el borrador, va en la copia y deja solo un tope', function () {
        $campaign = $this->readyCampaign([$this->crowd(10)], ['daily_cap' => 100]);
        $patched = $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['pace' => ['size' => 50, 'every' => 10, 'hours' => ['from' => '10:00', 'to' => '16:00'], 'pause_at' => 30, 'resume_at' => 45]])->assertOk();
        expect($patched->json('pace'))->toBe(['size' => 50, 'every' => 10, 'hours' => ['from' => '10:00', 'to' => '16:00'], 'pause_at' => 30, 'resume_at' => 29])->and($patched->json('daily_cap'))->toBeNull();
        $campaign->refresh()->forceFill(['pace_state' => ['ignore' => ['at' => now()->toIso8601String()]]])->save();
        $copy = $this->postJson($this->api("/{$campaign->publicId()}/duplicate"))->assertCreated()->json();
        expect($copy['pace']['size'])->toBe(50)->and($this->inWs(fn () => Campaign::findByPublicId($copy['id']))->pace_state)->toBeNull();
    });

    it('no acepta un ritmo sin sentido', function () {
        $campaign = $this->readyCampaign([$this->crowd(10)]);
        foreach ([['size' => 1, 'every' => 10], ['size' => 50, 'every' => 7], ['size' => 50, 'every' => 10, 'hours' => 'siempre'], ['size' => 50, 'every' => 10, 'hours' => ['from' => '18:00', 'to' => '08:00']], ['size' => 50, 'every' => 10, 'pause_at' => 9000]] as $bad) {
            $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['pace' => $bad])->assertUnprocessable();
        }
        expect(Pace::from(['size' => 'x']))->toBeNull();
    });

    it('cuándo terminaría con otro ritmo se ve sin guardar nada', function () {
        $campaign = $this->readyCampaign([$this->crowd(100)]);
        $url = $this->api("/{$campaign->publicId()}/pace/preview");
        $slow = $this->actingAs($this->owner)->postJson($url, ['pace' => ['size' => 10, 'every' => 60, 'hours' => 'legal']])->assertOk()->json('forecast');
        // De 9:00 a 18:00, una por hora: diez tandas.
        expect($slow)->toMatchArray(['batches' => 10, 'ends_at' => self::bogota('2026-11-24 18:00:00')->utc()->toIso8601String()]);
        $later = $this->postJson($url, ['pace' => ['size' => 50, 'every' => 10, 'hours' => 'legal'], 'send_mode' => 'scheduled', 'send_at' => self::bogota('2026-11-26 10:00:00')->toIso8601String()])->assertOk()->json('forecast');
        expect($later['starts_at'])->toBe(self::bogota('2026-11-26 10:00:00')->utc()->toIso8601String())->and($later['ends_at'])->toBe(self::bogota('2026-11-26 10:10:00')->utc()->toIso8601String());
        expect($campaign->refresh()->pace)->toBeNull();
    });
});
