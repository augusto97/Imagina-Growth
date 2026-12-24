<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

/** El par de llaves con el que firman sus correos los clientes de las pruebas: hacerlo toma un rato, así que es uno solo por proceso. */
final class MailKeys
{
    /** @var array{private: string, record: string}|null */
    private static ?array $pair = null;

    public static function private(): string
    {
        return self::pair()['private'];
    }

    /** Lo que publica el dominio en su DNS. */
    public static function record(): string
    {
        return self::pair()['record'];
    }

    /** @return array{private: string, record: string} */
    private static function pair(): array
    {
        if (self::$pair === null) {
            $key = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            assert($key !== false);
            openssl_pkey_export($key, $private);
            $public = (string) (openssl_pkey_get_details($key)['key'] ?? '');
            self::$pair = ['private' => $private, 'record' => 'v=DKIM1; k=rsa; p='.preg_replace('/-----[A-Z ]+-----|\s+/', '', $public)];
        }

        return self::$pair;
    }
}
