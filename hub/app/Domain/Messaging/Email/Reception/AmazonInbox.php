<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Reception;

use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Inbound\MailHeaders;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trae los correos que Amazon SES dejó en su sitio (0.96.0, docs/diseno/correo-que-entra.md §6): lo baja, lo guarda aquí (`ReceiveEmail`) y,
 * apenas quedó guardado, lo borra de allá. Si algo falla lanza un error y el correo sigue en Amazon: lo reintenta quien avisó o, si ya se
 * cansó, `sweep()`. Traerlo dos veces es un solo correo.
 */
final class AmazonInbox
{
    /** Lo que Amazon escribe para comprobar que puede. */
    private const TEST = 'AMAZON_SES_SETUP_NOTIFICATION';

    /** A esta edad, quien avisó ya tuvo varias oportunidades. */
    private const STUCK_MINUTES = 20;

    private const BATCH = 200;

    private ?S3Client $client = null;

    public function __construct(private readonly ReceivingClients $clients, private readonly ReceiveEmail $receive) {}

    /**
     * @param  string  $key  su nombre en Amazon
     * @param  list<string>  $recipients  a quién le llegó, según Amazon
     * @param  string  $headers  quién lo mandó y su asunto (como cabeceras), por si pesa tanto que no se baja
     */
    public function take(string $key, array $recipients, bool $spam = false, bool $virus = false, string $headers = ''): void
    {
        if (array_filter($recipients, fn (string $r): bool => Mailboxes::find($r) !== null) === []) {
            $this->forget($key); // la dirección ya no existe: ni se baja

            return;
        }
        try {
            $size = (int) ($this->client()->headObject($this->object($key))['ContentLength'] ?? 0);
            if ($size > ReceiveEmail::MAX_BYTES) {
                $this->receive->tooLarge($headers, $recipients, $size, $key);
            } else {
                $this->receive->accept((string) $this->client()->getObject($this->object($key))['Body'], $recipients, $spam, $virus);
            }
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 404 || $e->getAwsErrorCode() === 'NoSuchKey') {
                return; // ya se trajo: este aviso estaba repetido
            }
            throw $e;
        }
        $this->forget($key);
    }

    /**
     * Los que se quedaron: el panel estuvo caído más de lo que Amazon insiste. A quién le llegaron y si son spam lo dicen las cabeceras que
     * Amazon les pone encima.
     *
     * @return int cuántos se recogieron
     */
    public function sweep(): int
    {
        if (Reception::bucket() === null) {
            return 0;
        }
        $done = 0;
        foreach ((array) ($this->client()->listObjectsV2(['Bucket' => Reception::bucket(), 'MaxKeys' => self::BATCH])['Contents'] ?? []) as $object) {
            $key = (string) ($object['Key'] ?? '');
            if ($key === '' || CarbonImmutable::parse((string) ($object['LastModified'] ?? 'now'))->gt(now()->subMinutes(self::STUCK_MINUTES))) {
                continue;
            }
            if (str_ends_with($key, self::TEST)) {
                $this->forget($key);

                continue;
            }
            try {
                $head = (string) $this->client()->getObject($this->object($key) + ['Range' => 'bytes=0-262143'])['Body'];
                $headers = MailHeaders::parse((string) (preg_split('/\r?\n\r?\n/', $head, 2)[0] ?? ''));
                $verdict = fn (string $name): bool => strtoupper(trim((string) $headers->raw($name))) === 'FAIL';
                $this->take($key, self::recipients($headers), $verdict('X-SES-Spam-Verdict'), $verdict('X-SES-Virus-Verdict'), (string) (preg_split('/\r?\n\r?\n/', $head, 2)[0] ?? ''));
                $done++;
            } catch (Throwable $e) {
                Log::warning('igr.mail.sweep_failed', ['error' => $e instanceof AwsException ? $e->getAwsErrorCode() : $e::class]);
            }
        }

        return $done;
    }

    /** @return list<string> las nuestras, entre todas las que dice el correo */
    private static function recipients(MailHeaders $headers): array
    {
        preg_match('/\sfor\s+<?([^\s<>;]+@[^\s<>;]+)>?/i', (string) $headers->raw('received'), $m);
        $out = isset($m[1]) ? [strtolower($m[1])] : [];
        foreach (['to', 'cc', 'delivered-to', 'x-forwarded-to', 'x-original-to'] as $name) {
            foreach (MailAddress::all($headers->raw($name)) as $address) {
                $out[] = $address->email;
            }
        }

        return array_values(array_unique($out));
    }

    private function forget(string $key): void
    {
        try {
            $this->client()->deleteObject($this->object($key));
        } catch (AwsException $e) {
            // Ya está guardado aquí; allá se borra solo a los días (`ReceivingSetup::KEEP_DAYS`).
            Log::warning('igr.mail.not_deleted', ['code' => $e->getAwsErrorCode()]);
        }
    }

    /** @return array{Bucket: string, Key: string} */
    private function object(string $key): array
    {
        return ['Bucket' => (string) Reception::bucket(), 'Key' => $key];
    }

    private function client(): S3Client
    {
        return $this->client ??= $this->clients->storage();
    }
}
