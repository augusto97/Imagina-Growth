<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.45.0: Meta no entregó un marketing porque la persona ya recibió muchos de todas las empresas (131049). El próximo
 * marketing por WhatsApp a esa persona espera y, si pasa con varias personas en el día, el dueño recibe un aviso.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Martes, dentro del horario legal de Colombia.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
});

/** Un marketing de WhatsApp ya enviado a esa persona. */
function limitOutbound($test, Contact $contact, string $providerId, string $kind = 'marketing'): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $contact, $providerId, $kind) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => $kind,
            'source_type' => 'campaign', 'source_id' => 'cmp_1', 'status' => 'sent', 'queued_at' => now()->subMinute(), 'sent_at' => now()->subMinute(), 'payload' => ['to' => 'x'],
        ])->save();

        return $m;
    });
}

/** Meta avisa que no entregó ese mensaje con el código dado. */
function limitFailed($test, string $providerId, int $code = 131049)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '1111'],
        'statuses' => [['id' => $providerId, 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(),
            'errors' => [['code' => $code, 'title' => 'This message was not delivered to maintain healthy ecosystem engagement.']]]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], (string) $body);
}

function limitPolicy($test, Contact $contact, MessageKind $kind, Channel $channel = Channel::WhatsApp): PolicyDecision
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => app(SendPolicy::class)->check(
        new PolicyRequest($test->ws, $contact->fresh(), $channel, $kind, 'campaign'),
    ));
}

it('131049: el próximo marketing por WhatsApp a esa persona espera 24 h; el servicio, la utilidad y el correo no', function () {
    Queue::fake([DeliverTeamNotice::class]);
    $message = limitOutbound($this, $this->contact, 'wamid.LIM1');
    limitFailed($this, 'wamid.LIM1')->assertOk();

    expect(Message::withoutWorkspaceScope()->find($message->id)->only(['status', 'error_code']))->toBe(['status' => 'failed', 'error_code' => '131049']);

    $held = limitPolicy($this, $this->contact, MessageKind::Marketing);
    expect($held->deferred())->toBeTrue()
        ->and($held->reason)->toBe(PolicyDecision::META_MARKETING_LIMIT)
        ->and($held->until?->getTimestamp())->toBe(now()->addHours(MetaMarketingLimit::HOLD_HOURS)->getTimestamp());

    // El servicio solo mira su ventana de 24 h (aquí cerrada), nunca esta espera.
    expect(limitPolicy($this, $this->contact, MessageKind::Service)->reason)->toBe(PolicyDecision::OUTSIDE_24H_WINDOW)
        ->and(limitPolicy($this, $this->contact, MessageKind::Transactional)->allowed())->toBeTrue()
        ->and(limitPolicy($this, $this->contact, MessageKind::Utility)->allowed())->toBeTrue()
        ->and(limitPolicy($this, $this->contact, MessageKind::Marketing, Channel::Email)->allowed())->toBeTrue();

    // No revoca el consentimiento (eso es el 131050) y pasada la espera vuelve a salir.
    $this->travel(MetaMarketingLimit::HOLD_HOURS)->hours();
    $this->travel(1)->minutes();
    expect(limitPolicy($this, $this->contact, MessageKind::Marketing)->allowed())->toBeTrue();
    Queue::assertNotPushed(DeliverTeamNotice::class);
});

it('131049: con cinco personas frenadas en el día avisa una sola vez al dueño', function () {
    Queue::fake([DeliverTeamNotice::class]);
    $people = app(CurrentWorkspace::class)->run($this->ws, function () {
        $out = [];
        foreach (range(1, MetaMarketingLimit::NOTICE_AT + 1) as $i) {
            $phone = '+5730012300'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $out[] = Contact::query()->create([
                'workspace_id' => $this->ws->id, 'first_name' => 'Persona '.$i, 'country' => 'CO',
                'phone' => $phone, 'phone_bidx' => BlindIndex::phone($this->ws->id, $phone),
            ]);
        }

        return $out;
    });
    foreach ($people as $i => $person) {
        limitOutbound($this, $person, 'wamid.LIMN'.$i);
        limitFailed($this, 'wamid.LIMN'.$i)->assertOk();
        if ($i === MetaMarketingLimit::NOTICE_AT - 2) {
            Queue::assertNotPushed(DeliverTeamNotice::class);
        }
    }
    // Meta repite el webhook de uno ya fallido: no cuenta otra vez.
    limitFailed($this, 'wamid.LIMN0')->assertOk();

    Queue::assertPushed(DeliverTeamNotice::class, 1);
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'messaging.meta_limit'
        && $j->notice['group'] === 'connections'
        && $j->notice['path'] === 'consentimiento?seccion=envios'
        && $j->notice['dedupe'] === 'meta_limit:2026-11-17');
});

it('otro error de Meta no frena el marketing de esa persona', function () {
    $message = limitOutbound($this, $this->contact, 'wamid.LIM2');
    limitFailed($this, 'wamid.LIM2', 131026)->assertOk();

    expect(Message::withoutWorkspaceScope()->find($message->id)->only(['status', 'error_code']))->toBe(['status' => 'failed', 'error_code' => '131026'])
        ->and(MetaMarketingLimit::until($this->ws->id, $this->contact->id))->toBeNull()
        ->and(limitPolicy($this, $this->contact, MessageKind::Marketing)->allowed())->toBeTrue();
});
