<?php

declare(strict_types=1);

use App\Domain\Messaging\Email\Inbound\DkimCheck;
use App\Domain\Messaging\Email\Inbound\DkimSignature;
use App\Domain\Messaging\Support\DnsResolver;
use Symfony\Component\Mime\Crypto\DkimOptions;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;

/*
 * ¿Qué dominio firmó este correo? (0.96.0, docs/diseno/correo-que-entra.md §5). Firma Symfony, que es otra implementación, y se comprueba
 * con la nuestra: si las dos entienden lo mismo, está bien.
 */

/** @return array{private: string, record: string} */
function dkimKey(int $bits = 2048): array
{
    static $keys = [];

    return $keys[$bits] ??= (function () use ($bits): array {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($key !== false);
        openssl_pkey_export($key, $private);
        $public = (string) (openssl_pkey_get_details($key)['key'] ?? '');

        return ['private' => $private, 'record' => 'v=DKIM1; k=rsa; p='.preg_replace('/-----[A-Z ]+-----|\s+/', '', $public)];
    })();
}

/** @param array<string, string> $records nombre => TXT */
function dkim(array $records): DkimCheck
{
    return new DkimCheck(new class($records) extends DnsResolver
    {
        /** @param array<string, string> $records */
        public function __construct(private readonly array $records) {}

        public function txt(string $name): array
        {
            return isset($this->records[$name]) ? ['otra cosa', $this->records[$name]] : [];
        }
    });
}

function bankEmail(): Email
{
    return (new Email)->from('Banco de Ejemplo <avisos@notificaciones.banco.example>')->to('ventas@negocio.example')->subject('Recibiste una transferencia de $120.000 — ¿la esperabas?')
        ->text("Valor:   \$120.000  \nDe: Ana Gómez\n\n\n")->html('<p>Valor: <b>$120.000</b></p>')->date(new DateTimeImmutable('2026-12-24 15:42:00'));
}

/** @param array<string, mixed> $options */
function signedBy(string $domain, array $options = [], int $bits = 2048, ?Email $email = null): string
{
    return (new DkimSigner(dkimKey($bits)['private'], $domain, 's1', $options))->sign($email ?? bankEmail())->toString();
}

const BANK_DNS = 's1._domainkey.banco.example';

it('dice qué dominio firmó, con cualquiera de las formas del estándar', function (string $header, string $body) {
    $raw = signedBy('banco.example', (new DkimOptions)->headerCanon($header)->bodyCanon($body)->toArray());
    $check = dkim([BANK_DNS => dkimKey()['record']]);

    expect($check->check($raw))->toEqual([new DkimSignature('banco.example', 's1', null, ['from', 'to', 'subject', 'date', 'mime-version', 'message-id'])])->and($check->senderDomain($raw))->toBe('banco.example')
        // guardado con saltos de Unix da lo mismo
        ->and($check->senderDomain(str_replace("\r\n", "\n", $raw)))->toBe('banco.example');
})->with([['relaxed', 'relaxed'], ['simple', 'simple'], ['relaxed', 'simple'], ['simple', 'relaxed']]);

it('un cambio en el valor, en el asunto o en el remitente la daña', function (string $from, string $to, string $problem) {
    $raw = signedBy('banco.example');
    expect(str_contains($raw, $from))->toBeTrue();

    expect(dkim([BANK_DNS => dkimKey()['record']])->check(str_replace($from, $to, $raw))[0]->problem)->toBe($problem);
})->with([
    ['120.000', '990.000', 'body'], ['Subject: ', 'Subject: Urgente ', 'signature'], ['From: Banco de Ejemplo', 'From: Banco Falso', 'signature'],
]);

it('los espacios de más que agrega un servidor en el camino no la dañan si la firma lo permite', function () {
    $relaxed = str_replace(['De: Ana', "\r\nSubject: "], ["De:  \t Ana", "\r\nSUBJECT :  \r\n "], signedBy('banco.example', (new DkimOptions)->headerCanon('relaxed')->bodyCanon('relaxed')->toArray()));

    expect(dkim([BANK_DNS => dkimKey()['record']])->senderDomain($relaxed))->toBe('banco.example')
        ->and(dkim([BANK_DNS => dkimKey()['record']])->senderDomain($relaxed."\r\n\r\n\r\n"))->toBe('banco.example');
});

it('la firma de otro dominio es buena, pero no prueba que sea del banco', function () {
    $raw = signedBy('envios.example');
    $check = dkim(['s1._domainkey.envios.example' => dkimKey()['record']]);

    expect($check->check($raw)[0]->valid())->toBeTrue()->and($check->senderDomain($raw))->toBeNull();
    // «banco.example.malo.example» y «otrobanco.example» tampoco
    foreach (['banco.example.malo.example', 'xnotificaciones.banco.example.co'] as $domain) {
        expect(dkim(["s1._domainkey.{$domain}" => dkimKey()['record']])->senderDomain(signedBy($domain)))->toBeNull();
    }
});

it('con dos remitentes, o con uno agregado arriba, no se confía en nadie', function () {
    $raw = signedBy('banco.example');
    $check = dkim([BANK_DNS => dkimKey()['record']]);

    expect($check->senderDomain("From: Banco Falso <x@malo.example>\r\n".$raw))->toBeNull()->and($check->check("From: Banco Falso <x@malo.example>\r\n".$raw))->toBe([])
        ->and($check->senderDomain(str_replace('From: Banco de Ejemplo', 'From: a@malo.example, Banco de Ejemplo', $raw)))->toBeNull()
        ->and($check->senderDomain("Subject: Hola\r\n\r\nsin remitente"))->toBeNull();
});

it('no vale una firma que deje agregar texto debajo, ni una vencida', function () {
    $check = dkim([BANK_DNS => dkimKey()['record']]);
    $partial = signedBy('banco.example', (new DkimOptions)->bodyCanon('simple')->bodyShowLength(true)->bodyMaxLength(40)->toArray());
    $expired = signedBy('banco.example', (new DkimOptions)->signatureExpirationDelay(3600)->toArray());

    expect($partial)->toMatch('/l=\s*40/')->and($check->check($partial)[0]->problem)->toBe('partial')->and($check->senderDomain($expired))->toBe('banco.example');
    $this->travel(2)->days();
    expect($check->check($expired)[0]->problem)->toBe('expired');
});

it('la llave tiene que ser del dominio, estar en uso y ser segura', function (string $record, ?string $problem) {
    $raw = signedBy('banco.example');

    expect(dkim([BANK_DNS => $record])->check($raw)[0]->problem)->toBe($problem);
})->with([
    'otra llave' => [fn (): string => 'v=DKIM1; p='.preg_replace('/^.*p=/', '', dkimKey(2049)['record']), 'signature'],
    'retirada' => ['v=DKIM1; k=rsa; p=', 'no_key'],
    'en pruebas' => [fn (): string => str_replace('v=DKIM1;', 'v=DKIM1; t=y;', dkimKey()['record']), 'testing'],
    'dañada' => ['v=DKIM1; k=rsa; p=bm8=', 'no_key'],
    'de otro tipo' => [fn (): string => str_replace('k=rsa', 'k=ed25519', dkimKey()['record']), 'no_key'],
    'no acepta sha256' => [fn (): string => str_replace('k=rsa', 'k=rsa; h=sha1', dkimKey()['record']), 'no_key'],
    'sin decir la versión' => [fn (): string => str_replace('v=DKIM1; ', '', dkimKey()['record']), null],
]);

it('sin la llave en el DNS no se puede comprobar', function () {
    expect(dkim([])->check(signedBy('banco.example'))[0]->problem)->toBe('no_key')->and(dkim([])->check(bankEmail()->toString()))->toBe([]);
});

it('una llave corta no sirve: hoy se rompe en horas', function () {
    expect(dkim([BANK_DNS => dkimKey(1024)['record']])->senderDomain(signedBy('banco.example', [], 1024)))->toBe('banco.example')
        ->and(dkim([BANK_DNS => dkimKey(768)['record']])->check(signedBy('banco.example', [], 768))[0]->problem)->toBe('weak_key');
});

it('también las firmas nuevas (ed25519), que Symfony todavía no hace', function () {
    $pair = sodium_crypto_sign_keypair();
    $body = "Valor: \$120.000\r\n";
    $tags = 'v=1; a=ed25519-sha256; c=relaxed/relaxed; d=banco.example; s=s1; h=from:subject; bh='.base64_encode(hash('sha256', $body, true)).'; b=';
    $signed = hash('sha256', "from:Banco <avisos@banco.example>\r\nsubject:Hola\r\ndkim-signature:{$tags}", true);
    $raw = "DKIM-Signature: {$tags}".base64_encode(sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($pair)))."\r\nFrom: Banco <avisos@banco.example>\r\nSubject: Hola\r\n\r\n{$body}";
    $record = 'v=DKIM1; k=ed25519; p='.base64_encode(sodium_crypto_sign_publickey($pair));

    expect(dkim([BANK_DNS => $record])->senderDomain($raw))->toBe('banco.example')
        ->and(dkim([BANK_DNS => $record])->check(str_replace('Subject: Hola', 'Subject: Otro', $raw))[0]->problem)->toBe('signature')
        ->and(dkim([BANK_DNS => dkimKey()['record']])->check($raw)[0]->problem)->toBe('no_key');
});

it('una firma vieja o mal escrita no vale', function (string $from, string $to, string $problem) {
    $raw = (string) preg_replace("/\r\n[ \t]+/", ' ', signedBy('banco.example'), 6);

    expect(dkim([BANK_DNS => dkimKey()['record']])->check(str_replace($from, $to, $raw))[0]->problem)->toBe($problem);
})->with([
    ['a=rsa-sha256', 'a=rsa-sha1', 'algorithm'], ['v=1', 'v=2', 'malformed'], ['i=@banco.example', 'i=@malo.example', 'malformed'], ['bh=', 'bh=AAAA', 'body'],
]);

it('un correo hecho para tardar no tarda', function () {
    $raw = str_replace("\r\n\r\n", "\r\n\r\n".str_repeat(' ', 2_000_000).'x'.str_repeat("\r\n", 400_000), signedBy('banco.example', (new DkimOptions)->bodyCanon('relaxed')->toArray()));
    $start = microtime(true);
    dkim([BANK_DNS => dkimKey()['record']])->check($raw);

    expect(microtime(true) - $start)->toBeLessThan(3.0);
});
