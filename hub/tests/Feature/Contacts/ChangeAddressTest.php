<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Corregir el teléfono y el correo desde el perfil (0.78.0, modulos.md M03): el dato, su índice ciego y sus identidades
 * cambian juntos, el permiso de promociones no pasa al nuevo, el chat no se pierde y, si es de otra persona, se ofrece unirlas.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->ana = addressPerson($this, 'Ana', '+573001110001', 'ana@ejemplo.com');
    $this->url = fn (Contact $c) => "/api/w/{$this->ws->publicId()}/contacts/{$c->publicId()}";
});

function addressPerson($t, string $name, ?string $phone, ?string $email = null): Contact
{
    return ($t->in)(function () use ($t, $name, $phone, $email) {
        $contact = Contact::query()->create(['workspace_id' => $t->ws->id, 'first_name' => $name, 'phone' => $phone, 'email' => $email, 'country' => 'CO',
            'phone_bidx' => $phone !== null ? BlindIndex::phone($t->ws->id, $phone) : null, 'email_bidx' => $email !== null ? BlindIndex::email($t->ws->id, $email) : null]);
        foreach (['phone_hash' => $contact->phone_bidx, 'email_hash' => $contact->email_bidx] as $type => $value) {
            if ($value !== null) {
                DB::table('contact_identities')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $t->ws->id, 'contact_id' => $contact->id, 'type' => $type, 'value' => $value]);
            }
        }

        return $contact;
    });
}

function addressConsent($t, Contact $contact, string $channel, string $status = 'granted'): void
{
    DB::table('contact_consents')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $t->ws->id, 'contact_id' => $contact->id, 'channel' => $channel, 'purpose' => 'marketing',
        'status' => $status, 'source' => 'checkout', $status === 'granted' ? 'granted_at' : 'revoked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
}

function addressIdentities($t, Contact $contact, string $type): array
{
    return DB::table('contact_identities')->where('workspace_id', $t->ws->id)->where('contact_id', $contact->id)->where('type', $type)->pluck('value')->all();
}

it('corrige el teléfono y el correo: dato, índice e identidades juntos, sin heredar el permiso y con constancia enmascarada', function () {
    foreach (['whatsapp', 'sms', 'email'] as $channel) {
        addressConsent($this, $this->ana, $channel);
    }
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '300 111 0009', 'email' => ' Ana.Ruiz@Ejemplo.com '])->assertOk()
        ->assertJsonPath('phone', '+573001110009')->assertJsonPath('email', 'ana.ruiz@ejemplo.com');

    $ana = $this->ana->fresh();
    $phone = BlindIndex::phone($this->ws->id, '+573001110009');
    $email = BlindIndex::email($this->ws->id, 'ana.ruiz@ejemplo.com');
    expect($ana->phone_bidx)->toBe($phone)->and($ana->email_bidx)->toBe($email)
        ->and(addressIdentities($this, $ana, 'phone_hash'))->toBe([$phone])
        ->and(addressIdentities($this, $ana, 'email_hash'))->toBe([$email])
        ->and(DB::table('contact_consents')->where('contact_id', $ana->id)->count())->toBe(0)
        ->and(DB::table('consent_events')->where('contact_id', $ana->id)->where('action', 'reset')->where('source', 'address_changed')->pluck('channel')->sort()->values()->all())->toBe(['email', 'sms', 'whatsapp']);

    $logs = DB::table('audit_logs')->whereIn('action', ['contact.phone_changed', 'contact.email_changed'])->pluck('changes')->implode(' ');
    expect($logs)->toContain('+57*******009')->toContain('consents_reset')
        ->not->toContain('3001110009')->not->toContain('3001110001')->not->toContain('ana.ruiz')->not->toContain('ana@ejemplo');

    // Guardar otra vez lo mismo no cambia nada ni deja otra constancia.
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '+57 300 111 0009'])->assertOk();
    expect(DB::table('audit_logs')->where('action', 'contact.phone_changed')->count())->toBe(1);
});

it('una baja sigue valiendo en el número nuevo y quitar el dato lo borra con su identidad', function () {
    addressConsent($this, $this->ana, 'whatsapp', 'revoked');
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '3001110009', 'email' => ''])->assertOk()->assertJsonPath('email', null);
    expect(DB::table('contact_consents')->where('contact_id', $this->ana->id)->pluck('status')->all())->toBe(['revoked'])
        ->and(addressIdentities($this, $this->ana, 'email_hash'))->toBe([])
        ->and($this->ana->fresh()->email_bidx)->toBeNull();
});

it('rechaza un teléfono o un correo que no sirven y no cambia nada', function () {
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '123', 'email' => 'ana@', 'city' => 'Cali'])->assertUnprocessable()->assertJsonValidationErrors(['phone', 'email']);
    expect($this->ana->fresh()->phone)->toBe('+573001110001')->and($this->ana->fresh()->getAttribute('city'))->toBeNull();
});

it('si ya es de otra persona dice de quién y ofrece unirlas; a quien no puede unir no le da sus datos', function () {
    $luis = addressPerson($this, 'Luis', '+573001110002');
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '3001110002', 'city' => 'Cali'])->assertUnprocessable()
        ->assertJsonPath('conflict.field', 'phone')->assertJsonPath('conflict.contact.id', $luis->publicId())->assertJsonPath('conflict.contact.name', 'Luis');
    expect($this->ana->fresh()->getAttribute('city'))->toBeNull();
    $res = $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing))->patchJson(($this->url)($this->ana), ['phone' => '3001110002'])->assertUnprocessable();
    expect($res->json('conflict.contact'))->toBeNull()->and($res->getContent())->not->toContain('Luis');

    // Unidas, el número ya es suyo y se puede poner.
    $this->actingAs($this->owner)->postJson(($this->url)($this->ana).'/merge', ['other_id' => $luis->publicId()])->assertOk();
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '3001110002'])->assertOk()->assertJsonPath('phone', '+573001110002');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent))->patchJson(($this->url)($this->ana), ['phone' => '3001110003'])->assertForbidden();
});

it('el chat abierto sigue siendo suyo si vuelve a escribir desde el número de antes', function () {
    ($this->in)(function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '1111', 'config' => []]);
        $write = fn (string $id) => app(InboundHandler::class)->handle($account, new InboundMessage(providerMessageId: $id, from: '573001110001', type: 'text', text: 'Hola', at: CarbonImmutable::now()));
        $write('wamid.A1');
        $chat = Conversation::query()->sole();
        $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['phone' => '3001110009'])->assertOk();
        // La ventana de 24 horas era del número anterior: al nuevo solo se le escribe con plantilla.
        expect($chat->fresh()->window_expires_at)->toBeNull()->and($chat->fresh()->contact_id)->toBe($this->ana->id);

        $write('wamid.A2');
        expect(Conversation::query()->sole()->id)->toBe($chat->id)
            ->and(Contact::query()->count())->toBe(1)
            ->and($this->ana->fresh()->phone)->toBe('+573001110001')
            ->and($chat->fresh()->window_expires_at)->not->toBeNull();
    });
});

it('cambiar una etiqueta o un dato avisa a los grupos en el momento', function () {
    ($this->in)(function () {
        Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Feria', 'kind' => 'dynamic', 'last_computed_at' => now(),
            'definition' => ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'tags', 'operator' => 'contains_any', 'value' => ['feria']]]]]);
        DependencyIndex::forget($this->ws->id);
    });
    Queue::fake([EvaluateContactSegmentsJob::class]);
    $this->actingAs($this->owner)->patchJson(($this->url)($this->ana), ['tags' => ['feria']])->assertOk();
    Queue::assertPushed(EvaluateContactSegmentsJob::class, fn ($job) => $job->contactId === $this->ana->id);
});
