<?php

use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Email\Reception\ReceivingSetup;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\InboundEmail;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Messaging\Support\MailboxFixtures;
use Tests\Feature\Messaging\Support\ReceptionFixtures;

/*
 * 0.96.0 (docs/diseno/correo-que-entra.md §6): «Preparar ahora» deja a Amazon SES recibiendo, sin tocar lo que ya tenga la cuenta, y el aviso de
 * que llegó un correo lo trae, lo guarda y lo borra de allá.
 */

uses(MailboxFixtures::class, ReceptionFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->setUpAmazon();
    $this->mxHosts = ['inbound-smtp.us-east-1.amazonaws.com'];
    $this->ensure = fn (): array => app(ReceivingSetup::class)->ensure();
    $this->step = fn (array $result, string $key): array => collect($result['steps'])->firstWhere('key', $key);
});

it('la primera vez crea todo, deja lista la recepción y la segunda no cambia nada', function () {
    config(['igr-messaging.inbound_mail.ready_for' => null]);
    expect(Mailboxes::ready())->toBeFalse();
    $first = ($this->ensure)();
    expect($first)->toMatchArray(['status' => 'ready', 'changed' => true, 'permissions' => []])
        ->and(collect($first['steps'])->pluck('status', 'key')->all())->toBe(['keys' => 'ok', 'region' => 'ok', 'domain' => 'ok', 'identity' => 'ok', 'bucket' => 'done', 'topic' => 'done', 'subscription' => 'done', 'rule' => 'done', 'mx' => 'ok'])
        ->and(Mailboxes::ready())->toBeTrue()
        ->and(Reception::topic())->toBe('arn:aws:sns:us-east-1:'.self::ACCOUNT.':'.Reception::name(self::ACCOUNT));

    // Privado, sin nada público, solo Amazon escribe (y solo por esta cuenta) y se vacía a los siete días.
    $asked = collect($this->asked->getArrayCopy());
    $of = fn (string $name): array => $asked->firstWhere('name', $name);
    expect($of('PutPublicAccessBlock')['PublicAccessBlockConfiguration'])->toBe(['BlockPublicAcls' => true, 'IgnorePublicAcls' => true, 'BlockPublicPolicy' => true, 'RestrictPublicBuckets' => true])
        ->and($of('PutBucketLifecycleConfiguration')['LifecycleConfiguration']['Rules'][0]['Expiration'])->toBe(['Days' => 7]);
    $policy = json_decode($of('PutBucketPolicy')['Policy'], true)['Statement'];
    expect($policy)->toHaveCount(1)
        ->and($policy[0])->toMatchArray(['Principal' => ['Service' => 'ses.amazonaws.com'], 'Action' => 's3:PutObject', 'Condition' => ['StringEquals' => ['AWS:SourceAccount' => self::ACCOUNT]]]);
    // La regla recibe solo nuestro dominio, revisa spam y virus, y avisa por nuestro tema.
    $rule = $this->aws['sets']['igr-mail'][0];
    expect($rule)->toMatchArray(['Enabled' => true, 'ScanEnabled' => true, 'Recipients' => ['entra.growth.test']])
        ->and($rule['Actions'])->toBe([['S3Action' => ['BucketName' => Reception::bucket(), 'TopicArn' => Reception::topic()]]])
        ->and($this->aws['active'])->toBe('igr-mail')
        ->and($of('Subscribe'))->toMatchArray(['Protocol' => 'https', 'Endpoint' => 'https://growth.test/webhooks/ses/inbound']);

    $this->asked->exchangeArray([]);
    $second = ($this->ensure)();
    expect($second)->toMatchArray(['status' => 'ready', 'changed' => false])
        ->and(array_intersect(['CreateBucket', 'Subscribe', 'CreateReceiptRule', 'UpdateReceiptRule', 'CreateReceiptRuleSet', 'SetActiveReceiptRuleSet', 'CreateEmailIdentity'], $this->askedNames()))->toBe([]);
});

it('con otro conjunto de reglas activo agrega la suya y no toca nada más', function () {
    $theirs = [['Name' => 'facturas', 'Enabled' => true, 'Recipients' => ['facturas@otra.co'], 'Actions' => [['StopAction' => ['Scope' => 'RuleSet']]]], ['Name' => 'todo', 'Enabled' => true, 'Recipients' => []]];
    $this->aws['sets'] = ['principal' => $theirs, 'viejo' => [['Name' => 'x']]];
    $this->aws['active'] = 'principal';

    $result = ($this->ensure)();
    expect($result['status'])->toBe('ready')
        ->and(($this->step)($result, 'rule')['detail'])->toContain('«principal»')->toContain('quedaron igual')
        ->and($this->aws['active'])->toBe('principal')
        ->and(array_slice($this->aws['sets']['principal'], 1))->toBe($theirs) // en su orden, sin cambios
        ->and($this->aws['sets']['principal'][0]['Recipients'])->toBe(['entra.growth.test'])
        ->and($this->aws['sets']['principal'][0]['Actions'])->toHaveCount(1) // sin «Stop»: las demás siguen viendo lo que les toca
        ->and($this->aws['sets']['viejo'])->toBe([['Name' => 'x']])
        ->and($this->askedNames())->not->toContain('SetActiveReceiptRuleSet')->not->toContain('CreateReceiptRuleSet');

    // Alguien apagó la nuestra: se arregla sin mover las otras.
    $this->aws['sets']['principal'][0]['Enabled'] = false;
    expect(($this->step)(($this->ensure)(), 'rule')['status'])->toBe('done')
        ->and($this->aws['sets']['principal'][0]['Enabled'])->toBeTrue()
        ->and(array_slice($this->aws['sets']['principal'], 1))->toBe($theirs);
});

it('sin un permiso dice cuál es, en su paso, y sigue con lo que no depende de él', function (string $operation, string $permission, string $step) {
    if (in_array($operation, ['CreateEmailIdentity'], true)) {
        [$this->aws['identities'], $this->aws['verified']] = [[], []];
    }
    if ($operation === 'UpdateReceiptRule') {
        $this->aws['sets'] = ['principal' => [['Name' => Reception::name(), 'Enabled' => false]]];
        $this->aws['active'] = 'principal';
    }
    $this->aws['denied'] = [$operation];
    $result = ($this->ensure)();
    expect(($this->step)($result, $step))->toMatchArray(['status' => 'missing', 'permission' => $permission])
        ->and(($this->step)($result, $step)['detail'])->toContain($permission)
        ->and($result['permissions'])->toBe([$permission])
        ->and($result['status'])->toBe('incomplete')
        ->and(Mailboxes::ready())->toBeFalse()
        ->and(array_merge(...array_values(ReceivingSetup::PERMISSIONS)))->toContain($permission);
    // Con el permiso puesto, la segunda vez queda.
    $this->aws['denied'] = [];
    [$this->aws['identities'], $this->aws['verified']] = [['entra.growth.test'], ['entra.growth.test']];
    expect(($this->ensure)()['status'])->toBe('ready');
})->with([
    ['CreateBucket', 's3:CreateBucket', 'bucket'],
    ['PutPublicAccessBlock', 's3:PutBucketPublicAccessBlock', 'bucket'],
    ['PutBucketLifecycleConfiguration', 's3:PutLifecycleConfiguration', 'bucket'],
    ['PutBucketPolicy', 's3:PutBucketPolicy', 'bucket'],
    ['GetObject', 's3:GetObject', 'bucket'],
    ['DeleteObject', 's3:DeleteObject', 'bucket'],
    ['CreateTopic', 'sns:CreateTopic', 'topic'],
    ['SetTopicAttributes', 'sns:SetTopicAttributes', 'topic'],
    ['Subscribe', 'sns:Subscribe', 'subscription'],
    ['ListSubscriptionsByTopic', 'sns:ListSubscriptionsByTopic', 'subscription'],
    ['DescribeActiveReceiptRuleSet', 'ses:DescribeActiveReceiptRuleSet', 'rule'],
    ['CreateReceiptRuleSet', 'ses:CreateReceiptRuleSet', 'rule'],
    ['CreateReceiptRule', 'ses:CreateReceiptRule', 'rule'],
    ['UpdateReceiptRule', 'ses:UpdateReceiptRule', 'rule'],
    ['SetActiveReceiptRuleSet', 'ses:SetActiveReceiptRuleSet', 'rule'],
    ['GetEmailIdentity', 'ses:GetEmailIdentity', 'identity'],
    ['CreateEmailIdentity', 'ses:CreateEmailIdentity', 'identity'],
]);

it('sin permiso para mirar el sitio de los correos lo dice cuando ya existía', function () {
    ($this->ensure)();
    $this->aws['denied'] = ['HeadBucket'];
    expect(($this->step)(($this->ensure)(), 'bucket'))->toMatchArray(['status' => 'missing', 'permission' => 's3:ListBucket']);
});

it('dice todos los permisos que faltan de una vez', function () {
    $this->aws['denied'] = ['CreateBucket', 'CreateTopic', 'DescribeActiveReceiptRuleSet', 'GetEmailIdentity'];
    $result = ($this->ensure)();
    expect($result['permissions'])->toBe(['ses:GetEmailIdentity', 's3:CreateBucket', 'sns:CreateTopic', 'ses:DescribeActiveReceiptRuleSet'])
        ->and(($this->step)($result, 'subscription')['status'])->toBe('waiting');
});

it('en una región que no recibe lo dice y no crea nada; con otra región para recibir, sí', function () {
    config(['igr-messaging.ses.region' => 'ca-west-1']);
    $result = ($this->ensure)();
    expect(($this->step)($result, 'region'))->toMatchArray(['status' => 'missing'])
        ->and(($this->step)($result, 'region')['detail'])->toContain('ca-west-1')->toContain('Región donde se recibe')
        ->and($this->askedNames())->toBe([]);

    config(['igr-messaging.inbound_mail.region' => 'us-east-1']);
    expect(($this->ensure)()['status'])->toBe('ready');
});

it('un dominio que ya recibe correo no se toca', function () {
    $this->mxHosts = ['aspmx.l.google.com', 'alt1.aspmx.l.google.com'];
    $result = ($this->ensure)();
    expect(($this->step)($result, 'domain'))->toMatchArray(['status' => 'missing'])
        ->and(($this->step)($result, 'domain')['detail'])->toContain('aspmx.l.google.com')->toContain('entra.growth.test')
        ->and($this->askedNames())->toBe([]);

    $this->mxHosts = null; // no se pudo mirar: tampoco se sigue
    expect(($this->step)(($this->ensure)(), 'domain')['status'])->toBe('error')->and($this->askedNames())->toBe([]);

    config(['igr-messaging.inbound_mail.domain' => 'growth.test']); // el del panel
    $this->mxHosts = [];
    expect(($this->step)(($this->ensure)(), 'domain')['detail'])->toContain('es la dirección del panel')->and($this->askedNames())->toBe([]);
});

it('dice el registro MX que falta, con su valor, y si apunta a otra región', function () {
    $this->mxHosts = [];
    $record = ['type' => 'MX', 'name' => 'entra.growth.test', 'value' => '10 inbound-smtp.us-east-1.amazonaws.com'];
    $result = ($this->ensure)();
    expect(($this->step)($result, 'mx'))->toMatchArray(['status' => 'missing', 'records' => [$record]])
        ->and($result['status'])->toBe('incomplete')
        ->and($this->aws['active'])->toBe('igr-mail') // lo demás ya quedó
        ->and(Mailboxes::ready())->toBeFalse();

    $this->mxHosts = ['inbound-smtp.eu-west-1.amazonaws.com'];
    expect(($this->step)(($this->ensure)(), 'mx'))->toMatchArray(['status' => 'missing', 'records' => [$record]])
        ->and(($this->step)(($this->ensure)(), 'mx')['detail'])->toContain('eu-west-1');
});

it('si Amazon no ha comprobado el dominio pide sus registros; el principal sirve para el subdominio', function () {
    [$this->aws['identities'], $this->aws['verified']] = [[], []];
    $step = ($this->step)(($this->ensure)(), 'identity');
    expect($step['status'])->toBe('missing')->and($step['records'])->toHaveCount(3)
        ->and($step['records'][0])->toBe(['type' => 'CNAME', 'name' => 'aaa._domainkey.entra.growth.test', 'value' => 'aaa.dkim.amazonses.com']);

    [$this->aws['identities'], $this->aws['verified']] = [['growth.test'], ['growth.test']];
    expect(($this->step)(($this->ensure)(), 'identity'))->toMatchArray(['status' => 'ok', 'records' => []]);
});

it('una llave que no sirve o que falta se dice así', function () {
    $this->aws['errors'] = ['GetCallerIdentity' => ['InvalidClientTokenId', 403]];
    expect(($this->step)(($this->ensure)(), 'keys')['detail'])->toContain('no reconoce la llave');
    config(['igr-messaging.ses.key' => '']);
    expect(($this->step)(($this->ensure)(), 'keys')['detail'])->toContain('Falta la llave');
});

it('si Amazon todavía no confirma la dirección a la que avisa lo dice, y lo sabe la vez siguiente', function () {
    $this->aws['confirms'] = false;
    expect(($this->step)(($this->ensure)(), 'subscription'))->toMatchArray(['status' => 'missing']);
    $this->aws['subscriptions'][0]['SubscriptionArn'] = Reception::topic().':una';
    expect(($this->step)(($this->ensure)(), 'subscription')['status'])->toBe('ok');
    // Sin https no hay a quién avisarle.
    config(['app.url' => 'http://growth.test']);
    expect(($this->step)(($this->ensure)(), 'subscription')['detail'])->toContain('https');
});

it('confirma sola la suscripción que pide Amazon, y solo la de su tema', function () {
    ($this->ensure)();
    $confirm = ['Type' => 'SubscriptionConfirmation', 'Message' => 'Confirma', 'Token' => 't', 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=t'];
    $this->sns($confirm)->assertOk();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'Action=ConfirmSubscription'));
    $this->sns(['TopicArn' => 'arn:aws:sns:us-east-1:999999999999:igr-mail-otro'] + $confirm)->assertForbidden();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'Action=ConfirmSubscription'));
});

it('el aviso trae el correo, lo guarda y lo borra de Amazon; repetido es uno solo', function () {
    ($this->ensure)();
    $address = Mailboxes::address($this->box);
    $this->aws['objects']['correo-0001'] = $this->mail('Hola, ¿tienen pintura blanca?');
    $this->amazonNotice('correo-0001', $address)->assertOk();
    $email = InboundEmail::withoutWorkspaceScope()->sole();
    expect($email->state)->toBe('chat')->and($this->aws['objects'])->toBe([])->and($this->mailChats())->toHaveCount(1);

    $this->amazonNotice('correo-0001', $address)->assertOk(); // ya no está allá
    $this->aws['objects']['correo-0002'] = $this->mail('Otro'); // el mismo aviso, dos veces a la vez: el correo todavía estaba
    $copy = $this->aws['objects']['correo-0002'];
    $this->amazonNotice('correo-0002', $address)->assertOk();
    $this->aws['objects']['correo-0002'] = $copy;
    $this->amazonNotice('correo-0002', $address)->assertOk();
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(2)->and($this->aws['objects'])->toBe([]);
});

it('con otra firma, de otro tema, viejo o de otra región no se trae nada', function () {
    ($this->ensure)();
    $address = Mailboxes::address($this->box);
    $this->aws['objects']['correo-0001'] = $this->mail('Hola');
    $this->amazonNotice('correo-0001', $address, over: ['TopicArn' => 'arn:aws:sns:us-east-1:999999999999:atacante'])->assertForbidden();
    $this->amazonNotice('correo-0001', $address, over: ['Timestamp' => now()->subHours(3)->toIso8601String()])->assertForbidden();
    $this->amazonNotice('correo-0001', $address, over: ['SigningCertURL' => 'https://sns.eu-west-1.amazonaws.com/SimpleNotificationService-0123456789abcdef0123456789abcdef.pem'])->assertForbidden();
    $this->sns(['Type' => 'Notification', 'Message' => '{}'], fn (array $m): array => ['Message' => '{"notificationType":"Received"}'] + $m)->assertForbidden();
    // El tema de los eventos de envío no sirve aquí, ni al revés.
    config(['igr-messaging.ses.sns_topic_arn' => 'arn:aws:sns:us-east-1:'.self::ACCOUNT.':igr-ses']);
    $this->amazonNotice('correo-0001', $address, over: ['TopicArn' => 'arn:aws:sns:us-east-1:'.self::ACCOUNT.':igr-ses'])->assertForbidden();
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(0)->and($this->aws['objects'])->toHaveKey('correo-0001');
    // Uno que no trae correo (el de prueba de Amazon) se responde bien y ya.
    $this->sns(['Type' => 'Notification', 'Message' => 'Successfully validated SNS topic for Amazon SES event publishing.'])->assertOk();
});

it('si algo falla responde 503 y el correo sigue en Amazon; al reintentar entra', function () {
    ($this->ensure)();
    $address = Mailboxes::address($this->box);
    $this->aws['objects']['correo-0001'] = $this->mail('Hola');
    $this->aws['errors'] = ['GetObject' => ['SlowDown', 503]];
    $this->amazonNotice('correo-0001', $address)->assertStatus(503)->assertHeader('Retry-After');
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(0)->and($this->aws['objects'])->toHaveKey('correo-0001');
    $this->aws['errors'] = [];
    $this->amazonNotice('correo-0001', $address)->assertOk();
    expect(InboundEmail::withoutWorkspaceScope()->count())->toBe(1);
});

it('el spam y el virus van a «Otros» con quién lo mandó y el asunto; del virus no se guarda nada', function () {
    ($this->ensure)();
    $address = Mailboxes::address($this->box);
    $this->aws['objects']['correo-0001'] = $this->mail('Gane dinero ya', 'Premios <premios@oferta.example>', 'Ganó un premio');
    $this->amazonNotice('correo-0001', $address, ['spamVerdict' => ['status' => 'FAIL']])->assertOk();
    $spam = InboundEmail::withoutWorkspaceScope()->sole();
    expect([$spam->state, $spam->reason, $spam->subject, $spam->stored])->toBe(['other', 'spam', 'Ganó un premio', true])
        ->and($spam->writer)->toBe(['email' => 'premios@oferta.example', 'name' => 'Premios'])
        ->and($spam->writer_bidx)->toBe(BlindIndex::email($this->ws->id, 'premios@oferta.example'));

    $this->aws['objects']['correo-0002'] = $this->mail('Abra el archivo', 'Banco <avisos@banco.example>', 'Su factura');
    $this->amazonNotice('correo-0002', $address, ['virusVerdict' => ['status' => 'FAIL']])->assertOk();
    $virus = InboundEmail::withoutWorkspaceScope()->where('reason', 'virus')->sole();
    expect($virus->stored)->toBeFalse()->and($virus->subject)->toBe('Su factura')->and($this->aws['objects'])->toBe([]);
    // Lo que Amazon no supo decir no es spam.
    $this->aws['objects']['correo-0003'] = $this->mail('Hola');
    $this->amazonNotice('correo-0003', $address, ['spamVerdict' => ['status' => 'GRAY'], 'virusVerdict' => ['status' => 'PROCESSING_FAILED']])->assertOk();
    expect($this->mailChats())->toHaveCount(1);
});

it('uno de 24 MB entra; uno más grande que el tope no se baja y queda en «Otros» con quién lo mandó', function () {
    ($this->ensure)();
    $address = Mailboxes::address($this->box);
    $this->aws['objects']['correo-0001'] = $this->mail('Les mando el plano', also: fn ($m) => $m->attach(random_bytes(17_600_000), 'plano.pdf', 'application/pdf'));
    expect(strlen($this->aws['objects']['correo-0001']))->toBeGreaterThan(24_000_000);
    $this->amazonNotice('correo-0001', $address)->assertOk();
    expect($this->mailChats())->toHaveCount(1);

    $this->aws['objects']['correo-0002'] = 'x';
    $this->aws['sizes'] = ['correo-0002' => ReceiveEmail::MAX_BYTES + 1];
    $this->asked->exchangeArray([]);
    $this->amazonNotice('correo-0002', $address, common: ['from' => ['Luisa Gómez <luisa@cliente.example>'], 'subject' => 'Fotos de la obra', 'messageId' => '<grande@cliente.example>'])->assertOk();
    $big = InboundEmail::withoutWorkspaceScope()->where('reason', 'too_large')->sole();
    expect([$big->state, $big->stored, $big->subject, $big->size])->toBe(['other', false, 'Fotos de la obra', ReceiveEmail::MAX_BYTES + 1])
        ->and($big->writer['email'])->toBe('luisa@cliente.example')
        ->and($this->askedNames())->toBe(['HeadObject', 'DeleteObject']);
});

it('a una dirección que ya no existe ni se baja', function () {
    ($this->ensure)();
    $this->aws['objects']['correo-0001'] = $this->mail('Hola');
    $this->asked->exchangeArray([]);
    $this->amazonNotice('correo-0001', 'nadie-aqui@entra.growth.test')->assertOk();
    expect($this->askedNames())->toBe(['DeleteObject'])->and(InboundEmail::withoutWorkspaceScope()->count())->toBe(0);
});

it('recoge los que se quedaron en Amazon mientras el panel estuvo caído', function () {
    ($this->ensure)();
    $address = Mailboxes::address($this->box);
    $received = fn (string $spam = 'PASS'): string => "Return-Path: <luisa@cliente.example>\r\nReceived: from mail.cliente.example (mail.cliente.example [203.0.113.9])\r\n by inbound-smtp.us-east-1.amazonaws.com with SMTP id abc123\r\n for {$address};\r\n Thu, 24 Dec 2026 15:00:00 +0000 (UTC)\r\nX-SES-Spam-Verdict: {$spam}\r\nX-SES-Virus-Verdict: PASS\r\n";
    $this->aws['objects'] = ['AMAZON_SES_SETUP_NOTIFICATION' => 'prueba', 'correo-0001' => $received().$this->mail('Hola'), 'correo-0002' => $received('FAIL').$this->mail('Premio'), 'correo-0003' => $received().$this->mail('Recién llegado')];
    $this->aws['ages'] = ['correo-0003' => now()->subMinutes(2)->toIso8601String()]; // a este todavía lo está avisando Amazon
    $this->artisan('igr:mail:sweep')->expectsOutputToContain('2')->assertSuccessful();
    expect(InboundEmail::withoutWorkspaceScope()->orderBy('id')->pluck('reason')->all())->toBe([null, 'spam'])
        ->and(array_keys($this->aws['objects']))->toBe(['correo-0003']);
});

it('nada de lo que trae el correo queda en los registros', function () {
    ($this->ensure)();
    $lines = [];
    Log::listen(function ($log) use (&$lines) {
        $lines[] = $log->message.json_encode($log->context);
    });
    $this->aws['objects']['correo-0001'] = $this->mail('Mi clave es 9911', 'Luisa <luisa@cliente.example>', 'Secreto');
    $this->aws['errors'] = ['DeleteObject' => ['AccessDenied', 403]];
    $this->amazonNotice('correo-0001', Mailboxes::address($this->box))->assertOk();
    $this->aws['errors'] = ['GetObject' => ['InternalError', 500]];
    $this->amazonNotice('correo-0001', Mailboxes::address($this->box))->assertStatus(503);
    expect(implode("\n", $lines))->not->toBe('')->not->toContain('luisa@')->not->toContain('9911')->not->toContain('Secreto');
});
