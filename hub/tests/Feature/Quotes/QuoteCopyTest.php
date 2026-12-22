<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Quotes\Support\QuoteCapture;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * «¿A dónde te enviamos tu cotización?» (0.78.0): la persona recibe la copia con su precio y su enlace en lo que
 * escribió, la página solo lo dice si salió y, si no hay cómo enviarla, no lo promete.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    quoteFakeLeads();
    $this->calc = quoteCalculator($this->ws);
    $this->url = "/p/{$this->ws->publicId()}/cotizar/{$this->calc->publicId()}";
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->whatsapp = fn (string $provider) => ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => $provider,
        'display_name' => 'WhatsApp', 'identity' => '+57 300 000 0000', 'status' => 'active', 'is_default' => true]));
    $this->send = fn (array $contact) => $this->post($this->url, ['a' => ['area' => '40', 'tipo' => 'esmalte', 'extras' => ['techo']], 'c' => $contact])->assertStatus(303);
});

it('por un WhatsApp no oficial llega el precio con su enlace, sin ser publicidad', function () {
    $fake = FakeMessageDispatcher::install();
    ($this->whatsapp)('imagina_whats');
    ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567', 'email' => 'ana@example.com']);

    $quote = ($this->in)(fn () => Quote::query()->firstOrFail());
    expect($fake->dispatched)->toHaveCount(1);
    $m = $fake->dispatched[0];
    expect($m->channel)->toBe(Channel::WhatsApp)->and($m->kind)->toBe(MessageKind::Transactional)->and($m->sourceId)->toBe($quote->publicId())
        ->and($m->context['text'])->toContain('¡Hola, Ana!')->toContain('Pintura de interiores')->toContain('$686.000 – $839.000 COP')->toContain('Techo');
    // El enlace abre el precio que vio la persona.
    preg_match('#https?://\S+/r/\S+#', (string) $m->context['text'], $link);
    $this->get((string) parse_url($link[0] ?? '', PHP_URL_PATH))->assertOk()->assertSee('$686.000 – $839.000 COP');
});

it('por WhatsApp oficial solo con la plantilla aprobada del cotizador; si no, por correo', function () {
    $fake = FakeMessageDispatcher::install();
    $account = ($this->whatsapp)('meta_cloud');
    ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567', 'email' => 'ana@example.com']);
    expect($fake->dispatched)->toHaveCount(1)->and($fake->dispatched[0]->channel)->toBe(Channel::Email)
        ->and($fake->dispatched[0]->context['subject'])->toBe('Tu cotización: Pintura de interiores')->and($fake->dispatched[0]->context['html'])->toContain('$686.000');

    // El panel ofrece las aprobadas que no son de publicidad, y el cotizador guarda la elegida.
    $wa = ($this->in)(fn () => WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $account->id, 'name' => 'cotizacion', 'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => []]));
    $template = ($this->in)(fn () => Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Tu cotización', 'category' => 'utility', 'status' => 'active', 'wa_template_id' => $wa->id]));
    ($this->in)(fn () => Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Sin aprobar', 'category' => 'utility', 'status' => 'active']));
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/quotes/calculators")->assertOk()
        ->assertJsonPath('copy.whatsapp', 'template')->assertJsonPath('copy.templates', [['id' => $template->publicId(), 'name' => 'Tu cotización']]);
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/quotes/calculators/{$this->calc->publicId()}", ['capture' => ['whatsapp_template' => $template->publicId()] + QuoteCapture::defaults()])
        ->assertOk()->assertJsonPath('capture.whatsapp_template', $template->publicId());

    ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567', 'email' => 'ana@example.com']);
    $last = $fake->dispatched[1];
    expect($last->channel)->toBe(Channel::WhatsApp)->and($last->kind)->toBe(MessageKind::Utility)->and($last->templateId)->toBe($template->id)
        ->and($last->context['cotizacion'])->toMatchArray(['servicio' => 'Pintura de interiores', 'rango' => '$686.000 – $839.000 COP'])
        ->and($last->context['cotizacion']['enlace'])->toContain('/r/qt_');
});

it('si WhatsApp no la puede enviar va al correo, y solo a lo que la persona escribió', function () {
    $fake = FakeMessageDispatcher::install()->respondWith(fn (OutboundMessage $m) => $m->channel === Channel::WhatsApp ? DispatchResult::denied('suppressed') : null);
    ($this->whatsapp)('imagina_whats');
    ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567', 'email' => 'ana@example.com']);
    expect($fake->dispatched)->toHaveCount(1)->and($fake->dispatched[0]->channel)->toBe(Channel::Email);
    // Su correo ya está en la ficha, pero esta vez no lo escribió: no se le manda ahí.
    ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567']);
    expect($fake->dispatched)->toHaveCount(1)->and(($this->in)(fn () => Contact::query()->firstOrFail()->email))->toBe('ana@example.com');
});

it('la página dice por dónde salió, solo si salió, y nadie recibe más de tres al día', function () {
    Queue::fake();
    ($this->whatsapp)('imagina_whats');
    $location = (string) ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567'])->headers->get('Location');
    $this->get($location)->assertOk()->assertSee('Te enviamos una copia por WhatsApp.');
    ($this->in)(fn () => Message::query()->update(['status' => 'failed']));
    $this->get($location)->assertOk()->assertDontSee('Te enviamos una copia');

    foreach (range(1, 4) as $i) {
        ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567']);
    }
    expect(($this->in)(fn () => Message::query()->count()))->toBe(3)->and(($this->in)(fn () => Quote::query()->count()))->toBe(5);
});

it('sin cómo enviarla, la página no promete enviar nada', function () {
    ($this->in)(fn () => $this->calc->forceFill(['capture' => ['fields' => ['first_name', 'phone'], 'require' => 'phone'] + QuoteCapture::defaults()])->save());
    $this->get($this->url)->assertOk()->assertSee('Déjanos tus datos y mira tu precio')->assertDontSee('¿A dónde te enviamos');
    $location = (string) ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 4567'])->headers->get('Location');
    $this->get($location)->assertOk()->assertDontSee('Te enviamos una copia');

    ($this->whatsapp)('imagina_whats');
    $this->get($this->url)->assertSee('¿A dónde te enviamos tu cotización?');
});

it('desde una misma conexión no se le escribe a una lista de números ajenos', function () {
    Queue::fake();
    ($this->whatsapp)('imagina_whats');
    foreach (range(10, 18) as $i) {
        $this->travel(1)->minutes(); // sin chocar con el tope por minuto del formulario
        ($this->send)(['first_name' => 'Ana', 'phone' => '300 123 45'.$i]);
    }
    expect(($this->in)(fn () => Message::query()->count()))->toBe(6)->and(($this->in)(fn () => Quote::query()->count()))->toBe(9);

    // Otra persona, desde otra conexión, sí la recibe.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    ($this->send)(['first_name' => 'Luis', 'phone' => '300 123 4599']);
    expect(($this->in)(fn () => Message::query()->count()))->toBe(7);
});
