<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Ayudas de las pruebas de «Comprobar quién es» en el chat de la web (0.90.0): un negocio con el chat prendido, el navegador de un
 * visitante y los códigos que salen por correo. Todas llevan el prefijo `check`.
 */

/** «Casa Lila», en Bogotá, con Ana entre sus clientes y el correo saliendo (de mentira). */
function checkSetUp($test, bool $verify = true): void
{
    $test->useIngestInfrastructure();
    config(['mail.default' => 'array', 'mail.from.address' => 'avisos@growth.test']);
    app('mail.manager')->forgetMailers();
    $test->owner = $test->userWith2fa(['name' => 'Laura Pérez']);
    $test->ws = $test->workspaceFor($test->owner);
    $test->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'name' => 'Casa Lila'])->save();
    [$test->site, $test->secret] = $test->connectedSite($test->ws);
    $test->key = $test->site->public_key;
    $test->api = "/api/w/{$test->ws->publicId()}";
    $test->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($test->ws->fresh(), $fn);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $test->travelTo(CarbonImmutable::parse('2027-11-23 10:00:00', 'America/Bogota'));
    $test->widget = checkWidget($test, $verify);
    $test->ana = checkPerson($test, 'Ana', 'ana@correo.co');
}

/** El chat de la web prendido, con «Comprobar quién es» como se pida. */
function checkWidget($test, bool $verify): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    checkSwitch($test, $id, $verify);
    $test->actingAs($test->owner)->postJson("{$test->api}/onsite/widgets/{$id}/activate")->assertOk();

    return $id;
}

function checkSwitch($test, string $widget, bool $verify): void
{
    $variants = $test->actingAs($test->owner)->getJson("{$test->api}/onsite/widgets/{$widget}")->assertOk()->json('variants');
    $variants[0]['content']['verify'] = $verify;
    $test->actingAs($test->owner)->patchJson("{$test->api}/onsite/widgets/{$widget}", ['variants' => $variants])->assertOk()->assertJsonPath('variants.0.content.verify', $verify);
}

function checkPerson($test, string $name, ?string $email = null, ?string $phone = null): Contact
{
    return ($test->in)(function () use ($test, $name, $email, $phone) {
        [$mail, $cel] = [$email !== null ? BlindIndex::email($test->ws->id, $email) : null, $phone !== null ? BlindIndex::phone($test->ws->id, $phone) : null];
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'email' => $email, 'email_bidx' => $mail, 'phone' => $phone, 'phone_bidx' => $cel]);
        foreach (array_filter(['email_hash' => $mail, 'phone_hash' => $cel]) as $type => $value) {
            ContactIdentity::query()->insertOrIgnore(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'type' => $type, 'value' => $value, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }

        return $contact;
    });
}

/** La sesión de esa persona en la tienda, como la firma el plugin: queda con una cuenta en su perfil. */
function checkSession($test, Contact $contact, string $ref = 'wc:77'): string
{
    ($test->in)(fn () => ContactIdentity::query()->insertOrIgnore(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'type' => 'customer_ref',
        'value' => $test->site->id.':'.$ref, 'first_seen_at' => now(), 'last_seen_at' => now()]));

    return SiteToken::sign($test->secret, ['ref' => $ref, 'site' => $test->site->publicId(), 'exp' => now()->addHours(2)->getTimestamp()]);
}

function checkPost($test, string $path, array $body, string $ip = '181.50.2.1'): TestResponse
{
    return $test->call('POST', '/p/'.$test->key.'/'.$path, [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode($body));
}

/** Un mensaje del visitante; `v: 5` es el chat que muestra la tarjeta. */
function checkSay($test, string $text, ?string $token = null, array $extra = []): TestResponse
{
    return checkPost($test, 'chat/messages', $extra + ['aid' => 'aid-visita-0001', 'widget_id' => $test->widget, 'chat_token' => $token, 'user_token' => null,
        'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => $text, 'v' => 5]);
}

function checkPoll($test, ?string $token, int $version = 5): TestResponse
{
    return $test->call('GET', '/p/'.$test->key.'/chat/messages?'.http_build_query(['t' => $token, 'v' => $version, 'seen' => 1]), [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.2.1']);
}

function checkChat($test, string $token): Conversation
{
    return ($test->in)(fn () => Conversation::query()->whereKey(substr(ChatToken::verify($test->site, $token)['cnv'], 4))->firstOrFail());
}

/** Alguien pregunta por su pedido y se le pide que compruebe quién es. Devuelve su `chat_token`. */
function checkAsked($test, string $aid = 'aid-visita-0001', string $text = '¿Dónde va mi pedido 1045?'): string
{
    $token = checkSay($test, $text, null, ['aid' => $aid])->assertCreated()->json('chat_token');
    ($test->in)(fn () => app(ChatChecks::class)->ask($test->ws->fresh(), checkChat($test, $token)));

    return $token;
}

/** Los códigos que salieron por correo, del primero al último, con su destino. */
function checkMails(): array
{
    return collect(Mail::mailer()->getSymfonyTransport()->messages())->map(function ($sent) {
        $mail = $sent->getOriginalMessage();
        preg_match('/es (\d{6})\./', (string) $mail->getTextBody(), $m);

        return ['to' => $mail->getTo()[0]->getAddress(), 'code' => $m[1] ?? null, 'html' => (string) $mail->getHtmlBody(), 'text' => (string) $mail->getTextBody(), 'subject' => (string) $mail->getSubject()];
    })->values()->all();
}

function checkLastCode(): string
{
    $all = checkMails();

    return (string) $all[count($all) - 1]['code'];
}
