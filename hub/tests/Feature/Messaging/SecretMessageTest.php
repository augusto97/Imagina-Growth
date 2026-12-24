<?php

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Messaging\WebChat\Verify\CheckTemplate;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un mensaje que lleva algo que no se guarda (0.90.0, `SecretText`): el código para comprobar quién es en el chat de la web. Sale con él,
 * en `messages` queda tapado y, si ya venció, no sale. Es de servicio: también un domingo, sin consentimiento y antes que lo demás.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Domingo 22 de noviembre de 2026, 21:00 en Bogotá: fuera de la ventana de lo comercial.
    $this->travelTo(CarbonImmutable::parse('2026-11-22 21:00:00', 'America/Bogota'));
});

function sendSecret($test, Channel $channel, array $context, array $extra = []): DispatchResult
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, $test->contact->id, $channel, MessageKind::Authentication, 'system', context: $context,
        idempotencyKey: $extra['key'] ?? null, to: $extra['to'] ?? null, secret: '482913', secretSeconds: 600,
    )));
}

function secretMessage($test): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->sole());
}

it('por correo sale con el código y en la app queda tapado, también un domingo por la noche y sin consentimiento', function () {
    $sent = $this->fakeSes();
    app(CurrentWorkspace::class)->run($this->ws, fn () => DB::table('contact_consents')->delete());
    $result = sendSecret($this, Channel::Email, ['subject' => 'Tu código', 'text' => 'Es '.SecretText::MASK.'.', 'html' => '<b>'.SecretText::MASK.'</b>']);
    expect($result->status)->toBe(DispatchResult::QUEUED);

    $message = secretMessage($this);
    expect($message->status)->toBe('sent')->and($message->payload['text'])->toBe('Es '.SecretText::MASK.'.')
        ->and(json_encode($message->payload))->not->toContain('482913')
        ->and(json_encode($sent[0]))->toContain('482913')
        // Ya salió: no queda en ninguna parte.
        ->and(SecretText::open($this->ws->id, $message->id))->toBeNull();
});

it('va antes que todo lo demás y, si la cola se demoró y el código venció, no sale', function () {
    Queue::fake();
    $sent = $this->fakeSes();
    sendSecret($this, Channel::Email, ['subject' => 'Tu código', 'text' => 'Es '.SecretText::MASK.'.']);
    Queue::assertPushedOn('messages:live', SendMessageJob::class);
    $message = secretMessage($this);
    // Mientras espera está cifrado.
    expect(SecretText::open($this->ws->id, $message->id))->toBe('482913')->and((string) Cache::get('ws:'.$this->ws->id.':secret-text:'.$message->id))->not->toContain('482913');

    $this->travel(601)->seconds();
    Cache::flush();
    app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([new SendMessageJob($this->ws->id, $message->id), 'handle']));
    expect($message->fresh()->status)->toBe('failed')->and($message->fresh()->policy_reason)->toBe('expired')->and($sent)->toHaveCount(0);
});

it('por WhatsApp sale por la plantilla de autenticación del número, con el código en el texto y en el botón de copiar', function () {
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.C1']]])]);
    $template = app(CurrentWorkspace::class)->run($this->ws, fn () => WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'codigo_de_comprobacion', 'language' => 'es',
        'category' => 'AUTHENTICATION', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'add_security_recommendation' => true], ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]]]]));
    $result = sendSecret($this, Channel::WhatsApp, ['text' => 'Es '.SecretText::MASK.'.', 'wa_template' => ['name' => $template->name, 'language' => 'es', 'components' => CheckTemplate::components($template, SecretText::MASK)]]);
    expect($result->status)->toBe(DispatchResult::QUEUED);

    $request = collect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'graph.test')))->sole()[0];
    $body = $request->data();
    // Nunca por la vía comercial: es un mensaje de servicio.
    expect($request->url())->toEndWith('/1111/messages')->and($body['type'])->toBe('template')->and($body['template']['name'])->toBe('codigo_de_comprobacion')->and($body['template']['language'])->toBe(['code' => 'es'])
        ->and($body['template']['components'])->toBe([
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '482913']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => '482913']]],
        ]);
    $message = secretMessage($this);
    expect(json_encode($message->payload))->not->toContain('482913')->and($message->kind)->toBe(MessageKind::Authentication)->and($message->conversation_id)->toBeNull();
});

it('la plantilla se crea en Meta con el texto de seguridad, los minutos y el botón de copiar, y queda en revisión', function () {
    Http::fake(['graph.test/*' => Http::response(['id' => '9001', 'status' => 'PENDING', 'category' => 'AUTHENTICATION'])]);
    $template = app(CurrentWorkspace::class)->run($this->ws, fn () => CheckTemplate::create($this->wa, app(MetaCloudDriver::class)));
    $request = collect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'graph.test')))->sole()[0];
    expect($request->url())->toEndWith('/2222/message_templates')->and($request->data())->toBe(['name' => 'codigo_de_comprobacion', 'language' => 'es', 'category' => 'AUTHENTICATION', 'components' => [
        ['type' => 'BODY', 'add_security_recommendation' => true],
        ['type' => 'FOOTER', 'code_expiration_minutes' => 10],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copiar código']]],
    ]])->and($template->status)->toBe('PENDING')->and($template->meta_template_id)->toBe('9001');
    app(CurrentWorkspace::class)->run($this->ws, function () {
        expect(CheckTemplate::ready($this->ws))->toBeNull();
        WaTemplate::query()->update(['status' => 'APPROVED']);
        expect(CheckTemplate::ready($this->ws)['account']->id)->toBe($this->wa->id);
    });
});
