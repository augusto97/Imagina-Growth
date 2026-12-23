<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Lo que lee el asesor cuando algo no sale (0.84.0, auditoría C22): por qué y desde cuándo, en palabras y en la hora del negocio,
 * con esa misma hora para dejarlo programado. Antes leía «Intenta después de 2026-11-23T12:00:00+00:00» y «(billing_suspended)».
 */
beforeEach(function () {
    $this->setUpMessaging();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return new RenderedMessage(waTemplateName: 'promo', waLanguage: 'es', waComponents: []);
        }
    });
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]])]);
    $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'America/Bogota')); // domingo
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'last_message_at' => now()]));
    $this->promo = ($this->in)(function () {
        $approved = WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'promo', 'language' => 'es', 'category' => 'MARKETING',
            'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hola, tenemos descuento']]]);

        return Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'category' => 'marketing', 'name' => 'Promo', 'status' => 'ready', 'wa_template_id' => $approved->id]);
    });
    $this->url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}";
    $this->template = fn () => $this->actingAs($this->owner)->postJson("{$this->url}/messages", ['type' => 'template', 'client_id' => (string) Str::uuid(), 'template_id' => $this->promo->publicId()]);
    $this->sent = fn (): int => ($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->count());
});

it('un domingo dice por qué no sale la promoción y desde cuándo, y con esa hora queda programada y sale una vez', function () {
    $r = ($this->template)()->assertStatus(409);

    expect($r->json('message'))->toContain('domingo')->toContain('lunes 23 de noviembre a las 7:00 a. m.')->not->toMatch('/\d{4}-\d{2}-\d{2}|T\d{2}:/')
        ->and($r->json('until'))->toStartWith('2026-11-23T12:00:00')
        ->and($r->json('until_local'))->toBe('2026-11-23T07:00')
        ->and(($this->sent)())->toBe(0);

    $this->actingAs($this->owner)->postJson("{$this->url}/scheduled", ['at' => $r->json('until_local'), 'type' => 'template', 'template_id' => $this->promo->publicId()])
        ->assertCreated()->assertJsonPath('data.local', '2026-11-23T07:00');
    $this->travelTo(CarbonImmutable::parse('2026-11-23 07:01:00', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(($this->sent)())->toBe(1);
});

it('si ya recibió las promociones que le tocan, no le echa la culpa a la hora legal', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));
    ($this->template)()->assertCreated();
    $r = ($this->template)()->assertStatus(409);

    expect($r->json('message'))->toContain('ya recibió')->toContain('a. m.')->not->toContain('hora legal')
        ->and($r->json('until_local'))->toMatch('/^2026-11-\d{2}T\d{2}:\d{2}$/')
        ->and(($this->sent)())->toBe(1);
});

it('con la cuenta suspendida dice qué pasa y dónde se arregla', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['billing_status' => 'suspended']);
    $r = ($this->template)()->assertStatus(422);

    expect($r->json('reason'))->toBe('billing_suspended')
        ->and($r->json('message'))->toContain('pago pendiente')->toContain('Plan y facturación')->not->toContain('billing_suspended');
});

it('ningún motivo le llega al asesor como un código, en ningún canal', function (?Channel $channel) {
    $reasons = [...array_values(array_filter((new ReflectionClass(PolicyDecision::class))->getConstants(), 'is_string')), 'billing_suspended', 'duplicate', 'template_error', 'no_account',
        'plan_no_platform_email', 'sms_too_long', 'algo_nuevo_que_nadie_tradujo', ''];
    foreach ($reasons as $reason) {
        $words = InboxController::denied($reason, $channel);
        expect($words)->toMatch('/^[A-ZÁÉÍÓÚÑ¿«].{6,}\.$/u', "«{$reason}» dice: {$words}")->not->toMatch('/[a-z]_[a-z]|:[a-z]/', "«{$reason}» dice: {$words}");
    }
})->with([[null], [Channel::WhatsApp], [Channel::Web], [Channel::Messenger], [Channel::Instagram]]);

it('todo lo que puede esperar tiene su frase, y la hora para programarlo nunca cae antes', function () {
    foreach (['outside_hours', 'sunday', 'holiday', 'frequency_day', 'frequency_week', 'frequency_channel_week', 'frequency_preference', 'meta_marketing_limit', 'active_chat',
        'channel_restricted', 'channel_problem', 'channel_reconnecting', 'otro_motivo', null] as $reason) {
        expect(NotYet::message($this->ws, $reason, '2026-11-25T20:30:20+00:00'))->toContain('miércoles 25 de noviembre a las 3:31 p. m.')->not->toMatch('/[a-z]_[a-z]|:[a-z]/');
    }

    // Con segundos se sube al minuto siguiente; si es ya mismo, el primer minuto que se puede programar; si está muy lejos, no se ofrece.
    expect(NotYet::at($this->ws, '2026-11-25T20:30:20+00:00'))->toBe('2026-11-25T15:31')
        ->and(NotYet::at($this->ws, now()->addSeconds(20)->toIso8601String()))->toBe('2026-11-22T10:02')
        ->and(NotYet::at($this->ws, now()->addDays(40)->toIso8601String()))->toBeNull()
        ->and(NotYet::at($this->ws, null))->toBeNull()
        ->and(NotYet::message($this->ws, 'sunday', null))->toContain('domingo')->not->toContain(':');
});
