<?php

declare(strict_types=1);

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\SmtpDriver;
use App\Domain\Messaging\Email\Mailbox\MailLetter;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\ApiEmailFixtures;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * Escribir un correo desde un chat (0.96.0, docs/diseno/correo-que-entra.md §4): formato, archivos y copia en un solo correo, con una sola firma
 * y lo que la persona había escrito debajo. A quien se copia y pidió no recibir correos no se le manda, y lo que rebota se dice bien.
 */

uses(MailboxFixtures::class, ApiEmailFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
    Storage::fake('local');
    $this->owner->forceFill(['name' => 'Laura Pérez'])->save();
    $this->arrives($this->mail('¿Cuánto cuesta pintar una sala?', also: fn (Email $m) => $m->cc('Pedro <pedro@cliente.example>')));
    $this->chat = $this->mailChats()->sole();
});

/** Un archivo a la espera del envío, como el que se adjunta en el editor. */
function mailUpload($test, string $name = 'cotización.pdf', string $bytes = "%PDF-1.4\ncontenido"): string
{
    return ($test->in)(fn () => InboxMedia::upload($test->ws->id, $test->chat->id, UploadedFile::fake()->createWithContent($name, $bytes), own: true))['id'];
}

/** El aviso del proveedor de lo que pasó con un correo. */
function mailStatus($test, Message $message, array $status): void
{
    app(WebhookProcessor::class)->apply(new WebhookBatch(statuses: [['account' => null, 'update' => new StatusUpdate(...$status + ['providerMessageId' => (string) $message->provider_message_id, 'at' => CarbonImmutable::now()])]]), ['ses']);
}

it('un correo sale con su formato, sus archivos, su copia, la firma y lo que la persona había escrito', function () {
    $files = [mailUpload($this), mailUpload($this, 'lista de precios.pdf')];
    $this->answersMail($this->chat, "Hola *Luisa*:\n- sala\n- cocina\n\nMira [el catálogo](https://tienda.co/catalogo).", [
        'type' => 'media', 'upload_id' => $files[0], 'files' => [$files[1]], 'cc' => [['email' => 'Pedro@Cliente.example', 'name' => 'Pérez, "Pedro" Ñáñez']],
    ])->assertSuccessful();
    $sent = $this->lastSent();

    expect($this->sentCount())->toBe(1)->and($sent->html)->toContain('<strong>Luisa</strong>')->toContain('<li>sala</li>')->toContain('>el catálogo</a>')->toContain('Laura Pérez')->toContain('¿Cuánto cuesta pintar una sala?')
        ->and($sent->text)->toContain('el catálogo (http')->toContain("\nLaura Pérez\n")->toContain('> ¿Cuánto cuesta pintar una sala?')
        ->and($sent->cc[0]->email)->toBe('pedro@cliente.example')->and($sent->cc[0]->name)->toBe('Pérez, "Pedro" Ñáñez')
        ->and(array_map(fn ($a) => $a->name, $sent->attachments))->toBe(['cotización.pdf', 'lista de precios.pdf'])
        ->and(collect($this->ses)->last()['Destination']['CcAddresses'])->toBe(['pedro@cliente.example']);

    // En el chat: lo escrito, una sola vez, con su firma aparte.
    $message = $this->mailMessages($this->chat->id)->last();
    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->json('messages'))->last();
    expect($message->payload['text'])->not->toContain('Laura Pérez')->not->toContain('¿Cuánto cuesta')
        ->and($row['mail']['cc'])->toBe([['email' => 'pedro@cliente.example', 'name' => 'Pérez, "Pedro" Ñáñez']])->and($row['mail']['signature'])->toStartWith('Laura Pérez')
        ->and(collect($row['attachments'])->pluck('name')->all())->toBe(['cotización.pdf', 'lista de precios.pdf'])
        ->and(MessageAttachment::withoutWorkspaceScope()->where('message_id', $message->id)->count())->toBe(2);
    // «Ver cómo salió» es lo mismo que recibió.
    expect($this->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/messages/{$message->publicId()}/original")->json('data.html'))->toContain('Laura Pérez')->toContain('¿Cuánto cuesta pintar una sala?');
});

it('a quien se copia y contesta se le lee en el mismo chat', function () {
    $this->answersMail($this->chat, 'Ya te cotizo', ['cc' => [['email' => 'pedro@cliente.example']]])->assertSuccessful();
    $this->arrives($this->mail('Perfecto, gracias', from: 'Pedro <pedro@cliente.example>', also: $this->replies('ses-1@email.amazonses.com')));

    expect($this->mailChats())->toHaveCount(1)->and($this->mailMessages($this->chat->id)->last()->payload['mail']['guest'])->toBeTrue();
});

it('no se copia a quien pidió no recibir correos, a una dirección mala ni a la que recibe', function (string $email, string $says, ?string $reason = null) {
    if ($reason !== null) {
        ($this->in)(fn () => Suppression::add($this->ws->id, 'email', BlindIndex::email($this->ws->id, $email), $reason));
    }
    $answer = $this->answersMail($this->chat, 'Hola', ['cc' => [['email' => str_replace('BUZON', 'x', $email)]]]);
    expect($answer->status())->toBe(422)->and((string) $answer->json('message'))->toContain($says)->and($this->sentCount())->toBe(0);
})->with([
    'baja' => ['pedro@cliente.example', 'pidió no recibir', 'unsubscribe'], 'queja' => ['pedro@cliente.example', 'pidió no recibir', 'complaint'],
    'volvió' => ['pedro@cliente.example', 'no le llegan', 'bounce'], 'mal escrita' => ['pedro@', 'no es un correo válido'],
]);

it('un correo no lleva copia a sí mismo ni dos veces a la misma persona, y aguanta un asunto con saltos de línea', function () {
    $this->chat->forceFill(['subject' => "Pintura\r\nBcc: todos@cliente.example"])->save();
    $this->answersMail($this->chat, 'Hola', ['cc' => [['email' => 'LUISA@cliente.example'], ['email' => 'pedro@cliente.example'], ['email' => 'Pedro@cliente.example']]])->assertSuccessful();
    $sent = $this->lastSent();

    expect(array_map(fn ($a) => $a->email, $sent->cc))->toBe(['pedro@cliente.example'])->and($sent->subject)->toBe('Re: Pintura Bcc: todos@cliente.example')->and($sent->headers->has('bcc'))->toBeFalse();
    $many = array_map(fn (int $n): array => ['email' => "p{$n}@cliente.example"], range(1, 11));
    expect($this->answersMail($this->chat, 'Hola', ['cc' => $many])->status())->toBe(422);
});

it('nunca salen dos firmas', function () {
    $this->answersMail($this->chat, "Con gusto.\n\nLaura Pérez\nAsesora")->assertSuccessful();
    expect(substr_count($this->lastSent()->text, 'Laura Pérez'))->toBe(1);

    $this->actingAs($this->owner)->putJson('/api/me/mail-signature', ['off' => false, 'name' => 'Lau Pérez', 'role' => 'Asesora', 'phone' => '300 000 0000'])->assertOk()->assertJsonPath('data.role', 'Asesora');
    $this->answersMail($this->chat, 'Hola')->assertSuccessful();
    expect($this->lastSent()->text)->toContain("\nLau Pérez\nAsesora · ".$this->ws->name."\n300 000 0000");

    $this->putJson('/api/me/mail-signature', ['off' => true])->assertOk();
    $this->answersMail($this->chat, 'Hola')->assertSuccessful();
    expect($this->lastSent()->text)->not->toContain('Laura Pérez')->and($this->owner->refresh()->getRawOriginal('mail_signature'))->not->toContain('Lau');
});

it('la vista previa es el correo que sale', function () {
    $data = $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/mail-preview", ['text' => 'Hola *Luisa* <script>x</script>'])->assertOk()->json('data');
    expect($data['subject'])->toBe('Re: Pintura para la sala')->and($data['html'])->toContain('<strong>Luisa</strong>')->toContain('Laura Pérez')->toContain('¿Cuánto cuesta pintar una sala?')->not->toContain('<script>x');
    $this->postJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/mail-preview", ['text' => ''])->assertOk();
});

it('el chat dice desde dónde sale lo que se responda, a quién y a quiénes más', function () {
    $mail = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->json('account.mail');
    expect($mail())->toMatchArray(['to' => 'luisa@cliente.example', 'ready' => true, 'own' => true, 'from' => 'ventas@tienda.co', 'others' => [['email' => 'pedro@cliente.example', 'name' => 'Pedro']]])
        ->and($mail()['signature'])->toStartWith('Laura Pérez');

    ($this->in)(fn () => $this->box->forceFill(['public_address' => 'ventas@otrodominio.example'])->save());
    expect($mail())->toMatchArray(['own' => false, 'from' => 'hola@tienda.co', 'public' => 'ventas@otrodominio.example', 'ready' => true]);

    $this->email->forceFill(['status' => 'disconnected'])->save();
    config(['igr-notices.mail.enabled' => false, 'mail.default' => 'log']);
    expect($mail())->toMatchArray(['ready' => false, 'from' => null]);
});

it('lo que se puede deshacer y lo programado también llevan copia y varios archivos', function () {
    $url = "{$this->api}/inbox/conversations/{$this->chat->publicId()}";
    $client = (string) Str::uuid();
    $item = ['type' => 'media', 'client_id' => $client, 'text' => 'Va', 'upload_id' => mailUpload($this), 'files' => [mailUpload($this, 'dos.pdf')], 'cc' => [['email' => 'pedro@cliente.example']]];
    $held = $this->actingAs($this->owner)->postJson("{$url}/held", ['client_id' => $client, 'seconds' => 5, 'items' => [$item]])->assertCreated();
    expect($held->json('data.items.0.uploads.0.name'))->toBe('dos.pdf')->and($held->json('data.items.0.cc'))->toHaveCount(1)->and($held->getContent())->not->toContain('inbox/');
    $this->postJson("{$url}/held/{$client}/release")->assertOk();
    expect($this->sentCount())->toBe(1)->and($this->lastSent()->attachments)->toHaveCount(2)->and($this->lastSent()->cc)->toHaveCount(1);

    $later = ['type' => 'media', 'text' => 'Mañana', 'at' => '2026-12-18T09:00', 'upload_id' => mailUpload($this), 'files' => [mailUpload($this, 'dos.pdf')], 'cc' => [['email' => 'pedro@cliente.example']]];
    $this->postJson("{$url}/scheduled", $later)->assertCreated();
    expect($this->getJson("{$url}/later")->json('data.scheduled.0'))->toMatchArray(['more_files' => 1, 'cc' => ['pedro@cliente.example']]);
    $this->travelTo('2026-12-18 15:00:00');
    $this->artisan('igr:inbox:later');
    expect($this->sentCount())->toBe(2)->and($this->lastSent()->attachments)->toHaveCount(2)->and($this->lastSent()->cc)->toHaveCount(1);
});

it('por correo también van documentos de Office, con su nombre; un programa disfrazado, no', function () {
    $upload = fn (string $name, string $bytes) => $this->actingAs($this->owner)->post("{$this->api}/inbox/conversations/{$this->chat->publicId()}/attachments", ['file' => new UploadedFile(tap((string) tempnam(sys_get_temp_dir(), 'igr'), fn (string $path) => file_put_contents($path, $bytes)), $name, test: true)], ['Accept' => 'application/json']);
    expect($upload('precios de "mayo".csv', "a,b\n1,2\n")->assertCreated()->json())->toMatchArray(['name' => 'precios de mayo.csv', 'kind' => 'document'])
        ->and($upload('factura.docx', "MZ\x90\0\3\0\0\0\4\0\0\0\xff\xff\0\0\xb8\0\0\0\0\0\0\0@".str_repeat("\0", 200))->status())->toBe(422);
});

it('un correo muy largo o con archivos muy pesados no sale, y lo dice', function () {
    expect($this->answersMail($this->chat, str_repeat('a', 20001))->json('message'))->toContain('sobra 1 letra');
    $big = "%PDF-1.4\n".str_repeat('x', 8 * 1024 * 1024);
    $answer = $this->answersMail($this->chat, 'Van', ['type' => 'media', 'upload_id' => mailUpload($this, 'a.pdf', $big), 'files' => [mailUpload($this, 'b.pdf', $big)]]);
    expect($answer->status())->toBe(422)->and($answer->json('message'))->toContain('15 MB')->and($this->sentCount())->toBe(0);
});

it('si a quien iba en copia no le llega, se dice sin marcar el correo, y no se le copia más', function () {
    $this->answersMail($this->chat, 'Hola', ['cc' => [['email' => 'pedro@cliente.example']]])->assertSuccessful();
    $message = $this->mailMessages($this->chat->id)->last();
    mailStatus($this, $message, ['status' => 'bounced', 'recipient' => 'pedro@cliente.example', 'bounceType' => 'hard']);

    $row = collect($this->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->json('messages'))->last();
    expect($row['status'])->toBe('sent')->and($row['mail']['missed'])->toBe(['pedro@cliente.example'])
        ->and($this->answersMail($this->chat, 'Hola', ['cc' => [['email' => 'pedro@cliente.example']]])->status())->toBe(422)
        ->and($this->answersMail($this->chat, 'Hola')->isSuccessful())->toBeTrue();
});

it('un rebote viejo no impide responderle a quien hoy escribe con la firma de su dominio; una queja, sí', function () {
    $add = fn (string $reason) => ($this->in)(fn () => Suppression::add($this->ws->id, 'email', BlindIndex::email($this->ws->id, 'luisa@cliente.example'), $reason));
    $add('bounce');
    $this->travel(1)->hours();
    $this->arrives($this->mail('¿Sigues ahí?', also: $this->replies('m1@cliente.example')));
    expect($this->answersMail($this->chat, 'Hola')->status())->toBe(422);

    $this->arrives($this->mail('Soy yo', also: $this->replies('m1@cliente.example'), signed: true));
    $this->answersMail($this->chat, 'Hola')->assertSuccessful();
    expect($this->sentCount())->toBe(1);

    // Volvió otra vez: hasta que vuelva a escribir, no.
    $this->travel(1)->hours();
    mailStatus($this, $this->mailMessages($this->chat->id)->last(), ['status' => 'bounced', 'recipient' => 'luisa@cliente.example', 'bounceType' => 'hard']);
    expect($this->answersMail($this->chat, 'Hola')->status())->toBe(422);

    $this->travel(1)->hours();
    $add('complaint');
    $this->arrives($this->mail('Soy yo', also: $this->replies('m1@cliente.example'), signed: true));
    expect($this->answersMail($this->chat, 'Hola')->status())->toBe(422);
});

it('un buzón lleno no es una dirección que no existe', function () {
    $this->answersMail($this->chat, 'Hola')->assertSuccessful();
    mailStatus($this, $this->mailMessages($this->chat->id)->last(), ['status' => 'bounced', 'recipient' => 'luisa@cliente.example', 'bounceType' => 'soft']);
    $problem = collect($this->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}")->json('messages'))->last()['problem'];
    expect($problem['text'])->toContain('buzón de esa persona está lleno')->and($problem['retry'])->toBeTrue();
});

it('desde la ficha se empieza un correo con su asunto, y lo que conteste cae en ese chat', function () {
    $start = fn (array $more = []) => $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations", $more + ['contact_id' => $this->contact->publicId(), 'subject' => " Tu\r\nconvenio "]);
    $id = $start()->assertCreated()->json('conversation_id');
    expect($start()->assertOk()->json('conversation_id'))->toBe($id); // vacío, se usa otra vez
    $chat = Conversation::withoutWorkspaceScope()->findOrFail(PrefixedId::decode('cnv', $id));
    $this->answersMail($chat, 'Te cuento del convenio')->assertSuccessful();
    $sent = $this->lastSent();
    expect($sent->subject)->toBe('Tu convenio')->and($sent->to[0]->email)->toBe('ana@ejemplo.com')->and($sent->references)->toBe([])->and($sent->text)->not->toContain('escribió:');

    $this->arrives($this->mail('Me interesa', from: 'Ana <ana@ejemplo.com>', subject: 'Re: Tu convenio', also: $this->replies('ses-1@email.amazonses.com')));
    expect($this->mailMessages($chat->id))->toHaveCount(2)->and($start()->assertCreated()->json('conversation_id'))->not->toBe($id);

    ($this->in)(fn () => Suppression::add($this->ws->id, 'email', BlindIndex::email($this->ws->id, 'ana@ejemplo.com'), 'unsubscribe'));
    expect($start()->status())->toBe(422);
});

it('con cada proveedor, la copia y el archivo llegan', function (string $provider, callable $copies) {
    $this->sendGridKeys();
    Http::fake(['*' => Http::response(['id' => 'x', 'messageId' => 'x', 'MessageID' => 'x', 'message' => 'ok'], 202, ['X-Message-Id' => 'x'])]);
    Storage::disk('local')->put('inbox/x/out/a.pdf', '%PDF');
    $out = new OutgoingMessage('msg_1', 'luisa@cliente.example', false, 'Re: Pintura', MailLetter::body('Hola'), 'Hola', mail: ['reply_to' => 'ventas@tienda.co'],
        cc: [['email' => 'pedro@cliente.example', 'name' => 'Pérez, Pedro'], ['email' => 'otra@cliente.example']], files: [['path' => 'inbox/x/out/a.pdf', 'name' => 'cotización.pdf', 'mime' => 'application/pdf']]);
    $account = $this->apiAccount($provider);
    ($this->in)(fn () => expect(app(DriverRegistry::class)->for($provider)->send($account, $out)->ok)->toBeTrue());
    $request = Http::recorded()->last()[0];
    $body = $provider === 'mailgun' ? $request->body() : json_encode($request->data(), JSON_UNESCAPED_UNICODE);
    expect($copies($request))->toBeTrue()->and(str_contains((string) $body, 'cotización.pdf') || str_contains((string) $body, 'cotizaci'))->toBeTrue();
})->with([
    'brevo' => ['brevo', fn (Request $r): bool => $r['cc'] === [['email' => 'pedro@cliente.example', 'name' => 'Pérez, Pedro'], ['email' => 'otra@cliente.example']]],
    'postmark' => ['postmark', fn (Request $r): bool => $r['Cc'] === '"Pérez, Pedro" <pedro@cliente.example>, otra@cliente.example'],
    'resend' => ['resend', fn (Request $r): bool => $r['cc'] === ['"Pérez, Pedro" <pedro@cliente.example>', 'otra@cliente.example']],
    'sendgrid' => ['sendgrid', fn (Request $r): bool => array_column($r['personalizations'][0]['cc'], 'email') === ['pedro@cliente.example', 'otra@cliente.example']],
    'mailgun' => ['mailgun', fn (Request $r): bool => str_contains($r->body(), 'luisa@cliente.example,pedro@cliente.example,otra@cliente.example')],
]);

it('por el correo de la plataforma también van la copia y los archivos', function () {
    $this->email->forceFill(['status' => 'disconnected'])->save();
    config(['igr-notices.mail.enabled' => true, 'mail.default' => 'array', 'mail.from.address' => 'avisos@plataforma.example']);
    $this->answersMail($this->chat, 'Hola', ['type' => 'media', 'upload_id' => mailUpload($this), 'cc' => [['email' => 'pedro@cliente.example', 'name' => 'Pedro']]])->assertSuccessful();
    $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    expect($sent->getCc()[0]->getAddress())->toBe('pedro@cliente.example')->and($sent->getAttachments())->toHaveCount(1)->and($sent->getAttachments()[0]->getFilename())->toBe('cotización.pdf');
});

it('si el servidor propio rechaza a quien iba en copia, no se culpa a quien recibe', function () {
    $driver = new class extends SmtpDriver
    {
        protected function transport(ChannelAccount $account): TransportInterface
        {
            throw new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <pedro@cliente.example>: user unknown".', 550);
        }
    };
    $out = new OutgoingMessage('msg_1', 'luisa@cliente.example', false, 'x', 'Hola', 'Hola', cc: [['email' => 'pedro@cliente.example']]);
    $result = ($this->in)(fn () => $driver->send($this->email, $out));
    expect($result->errorCode)->toBe('copy_rejected')->and((string) $result->error)->toContain('pedro@cliente.example')
        ->and(Suppression::withoutWorkspaceScope()->pluck('value_bidx')->all())->toBe([BlindIndex::email($this->ws->id, 'pedro@cliente.example')]);
});
