<?php

use App\Domain\Consent\Models\ConsentEvent;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Domain\Messaging\Support\MetaMarketingPreference;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Detener promociones» y «Reanudar» desde WhatsApp (0.45.0, cumplimiento.md §5.1): Meta avisa con el campo
 * `user_preferences`; detener revoca el marketing de WhatsApp y reanudar solo devuelve el permiso que había.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    // Primero la fecha: los permisos de la preparación quedan de ayer (antes de los avisos de Meta).
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** Un aviso `user_preferences` de Meta firmado. */
function preferencePost($test, string $value, ?int $at = null, array $who = ['wa_id' => '573001234567'], string $category = 'marketing_messages')
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'user_preferences', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $who['wa_id'] ?? '', 'profile' => ['name' => 'Ana']]],
        'user_preferences' => [$who + ['detail' => 'User requested to '.$value.' marketing messages', 'category' => $category, 'value' => $value, 'timestamp' => $at ?? now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function waConsent($test, ?string $contactId = null): ?ContactConsent
{
    return ($test->in)(fn () => ContactConsent::query()->where('contact_id', $contactId ?? $test->contact->id)->where('channel', 'whatsapp')->where('purpose', 'marketing')->first());
}

it('detener revoca el marketing de WhatsApp con la hora de Meta; reanudar devuelve el permiso que había', function () {
    preferencePost($this, 'stop', now()->subMinutes(5)->getTimestamp())->assertOk();
    $c = waConsent($this);
    expect($c->status)->toBe('revoked')->and($c->source)->toBe(MetaMarketingPreference::SOURCE_STOP)
        ->and($c->revoked_at->getTimestamp())->toBe(now()->subMinutes(5)->getTimestamp())
        ->and(($this->in)(fn () => ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'email')->value('status')))->toBe('granted');
    $event = ($this->in)(fn () => ConsentEvent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->latest('occurred_at')->first());
    expect($event->evidence)->toMatchArray(['via' => 'user_preferences', 'provider' => 'meta_cloud', 'account' => $this->wa->publicId()]);

    // El mismo aviso otra vez no crea otra prueba.
    preferencePost($this, 'stop', now()->subMinutes(5)->getTimestamp())->assertOk();
    expect(($this->in)(fn () => ConsentEvent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->count()))->toBe(1);

    preferencePost($this, 'resume')->assertOk();
    $c = waConsent($this);
    expect($c->status)->toBe('granted')->and($c->source)->toBe(MetaMarketingPreference::SOURCE_RESUME);

    // Un «detener» viejo que llega tarde no pisa el «reanudar» más nuevo.
    preferencePost($this, 'stop', now()->subMinutes(2)->getTimestamp())->assertOk();
    expect(waConsent($this)->status)->toBe('granted');
});

it('reanudar no crea un permiso que no existía ni deshace una baja que la persona le dio al negocio', function () {
    // Se dio de baja escribiendo «BAJA»: reanudar en WhatsApp no la deshace.
    ($this->in)(fn () => app(UnsubscribeService::class)->unsubscribe($this->ws, $this->contact->id, 'whatsapp', 'channel', 'keyword'));
    $this->travel(1)->minutes();
    preferencePost($this, 'resume')->assertOk();
    expect(waConsent($this)->status)->toBe('revoked');

    // Alguien que nunca dio permiso: reanudar no le crea uno.
    $otro = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luis',
        'phone' => '+573007654321', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573007654321')]));
    preferencePost($this, 'resume', null, ['wa_id' => '573007654321'])->assertOk();
    expect(waConsent($this, $otro->id))->toBeNull();

    // Un permiso dado en el sitio después del «detener» gana aunque el aviso de Meta llegue tarde.
    DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $otro->id,
        'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted', 'source' => 'checkout', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    preferencePost($this, 'stop', now()->subHour()->getTimestamp(), ['wa_id' => '573007654321'])->assertOk();
    expect(waConsent($this, $otro->id)->status)->toBe('granted');

    // Otra categoría o un número que no es de nadie no hacen nada.
    preferencePost($this, 'stop', null, ['wa_id' => '573001234567'], 'utility_messages')->assertOk();
    preferencePost($this, 'stop', null, ['wa_id' => '573009999999'])->assertOk();
    expect(waConsent($this)->source)->not->toBe(MetaMarketingPreference::SOURCE_STOP);
});

it('busca a la persona por su BSUID cuando Meta no manda el número', function () {
    ($this->in)(fn () => ContactIdentity::query()->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id,
        'contact_id' => $this->contact->id, 'type' => 'wa_bsuid', 'value' => 'CO.13491208655302741918', 'first_seen_at' => now(), 'last_seen_at' => now()]));
    preferencePost($this, 'stop', null, ['wa_id' => '', 'user_id' => 'CO.13491208655302741918'])->assertOk();
    expect(waConsent($this)->status)->toBe('revoked');
});

it('el error 131050 es la misma señal: revoca y un «reanudar» después lo devuelve', function () {
    $message = ($this->in)(function () {
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'campaign', 'status' => 'sent',
            'provider_message_id' => 'wamid.STOPX', 'payload' => ['type' => 'template'], 'idempotency_key' => 'stopx'])->save();

        return $m;
    });
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '1111'], 'statuses' => [['id' => 'wamid.STOPX', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(),
            'errors' => [['code' => 131050, 'title' => 'User has stopped marketing messages']]]],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    expect(Message::withoutWorkspaceScope()->find($message->id)->status)->toBe('failed')
        ->and(waConsent($this)->only(['status', 'source']))->toBe(['status' => 'revoked', 'source' => MetaMarketingPreference::SOURCE_STOP]);

    $this->travel(1)->minutes();
    preferencePost($this, 'resume')->assertOk();
    expect(waConsent($this)->status)->toBe('granted');
    expect(DB::table('contact_consents')->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->count())->toBe(1);
});
