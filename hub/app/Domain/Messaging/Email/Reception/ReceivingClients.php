<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Reception;

use Aws\S3\S3Client;
use Aws\Ses\SesClient;
use Aws\SesV2\SesV2Client;
use Aws\Sns\SnsClient;
use Aws\Sts\StsClient;

/**
 * Los clientes de Amazon para recibir correos (0.96.0), con la misma llave con la que se envían (Plataforma → Ajustes → Amazon SES). Las
 * reglas de recepción solo están en la primera versión del API de SES. Las pruebas lo cambian por uno sin red.
 */
class ReceivingClients
{
    public function configured(): bool
    {
        return (string) config('igr-messaging.ses.key') !== '' && (string) config('igr-messaging.ses.secret') !== '';
    }

    public function rules(): SesClient
    {
        return new SesClient($this->options('2010-12-01'));
    }

    public function identities(): SesV2Client
    {
        return new SesV2Client($this->options('2019-09-27'));
    }

    public function storage(): S3Client
    {
        return new S3Client($this->options('2006-03-01'));
    }

    public function topics(): SnsClient
    {
        return new SnsClient($this->options('2010-03-31'));
    }

    public function account(): StsClient
    {
        return new StsClient($this->options('2011-06-15'));
    }

    /** @return array<string, mixed> */
    protected function options(string $version): array
    {
        return ['version' => $version, 'region' => Reception::region(), 'http' => ['connect_timeout' => 5, 'timeout' => 60],
            'credentials' => ['key' => (string) config('igr-messaging.ses.key'), 'secret' => (string) config('igr-messaging.ses.secret')]];
    }
}
