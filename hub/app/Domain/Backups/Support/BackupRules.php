<?php

declare(strict_types=1);

namespace App\Domain\Backups\Support;

/**
 * Las listas blancas de un pedido de copias. Son las mismas que aplica `growth-backup-dispatch` del lado de root
 * (infra/backup), que es el que manda: el panel valida antes para explicar el error en el formulario.
 */
final class BackupRules
{
    /** Nombre de servidor o IPv4: etiquetas de letras, números y guiones (nunca empieza con guion). */
    public const HOST = '/^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D';

    /** Usuario del Storage Box (uXXXXXX o uXXXXXX-subN) o de otro servidor SFTP. */
    public const USER = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D';

    /** Carpeta relativa, hasta 5 niveles; cada parte empieza con letra o número (sin «..», «.ssh» ni «/»). */
    public const PATH = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}(\/[A-Za-z0-9][A-Za-z0-9._-]{0,63}){0,4}$/D';

    /** A dónde van las copias (0.80.0). Un pedido o un estado sin tipo es `sftp`, como antes. */
    public const TYPES = ['sftp', 's3', 'drive'];

    /** Servicios de S3: el dominio de su dirección (null: Amazon no lleva; «otro», cualquiera público). */
    public const S3_PROVIDERS = [
        'aws' => null,
        'r2' => '/^[a-f0-9]{32}(\.(eu|us|fedramp))?\.r2\.cloudflarestorage\.com$/D',
        'b2' => '/^s3\.[a-z0-9-]+\.backblazeb2\.com$/D',
        'wasabi' => '/^s3(\.[a-z0-9-]+)?\.wasabisys\.com$/D',
        'spaces' => '/^[a-z0-9]+\.digitaloceanspaces\.com$/D',
        'hetzner' => '/^[a-z0-9]+\.your-objectstorage\.com$/D',
        'gcs' => '/^storage\.googleapis\.com$/D',
        'other' => null,
    ];

    /** Servicios que necesitan la región para firmar o para saber su dirección. */
    public const S3_WITH_REGION = ['aws', 'b2', 'wasabi', 'spaces', 'hetzner'];

    /** Nombre de bucket (sin «..», aparte). https://docs.aws.amazon.com/AmazonS3/latest/userguide/bucketnamingrules.html */
    public const BUCKET = '/^(?!.*\.\.)[A-Za-z0-9][A-Za-z0-9._-]{1,61}[A-Za-z0-9]$/D';

    public const REGION = '/^[a-z0-9][a-z0-9-]{1,39}$/D';

    /** Clave de acceso y clave secreta de S3: lo que usan los servicios, sin espacios ni comillas. */
    public const ACCESS_KEY = '/^[A-Za-z0-9][A-Za-z0-9._@+\/=:-]{2,127}$/D';

    public const SECRET_KEY = '/^[A-Za-z0-9+\/=_.~-]{8,256}$/D';

    /** Carpeta de Google Drive (se ve en Drive): letras con acentos, números, espacios, punto, guiones y paréntesis. */
    public const DRIVE_PATH = '/^[\p{L}\p{N}]([\p{L}\p{N} ._()–-]{0,62}[\p{L}\p{N}._)-])?(\/[\p{L}\p{N}]([\p{L}\p{N} ._()–-]{0,62}[\p{L}\p{N}._)-])?){0,4}$/uD';

    /** Heartbeat de Better Stack. */
    public const HEARTBEAT = '/^https:\/\/(uptime\.betterstack\.com|betteruptime\.com|uptime\.betteruptime\.com)\/api\/v1\/heartbeat\/[A-Za-z0-9_-]{8,128}$/D';

    /** Contraseñas y frase de cifrado: cualquier carácter menos los de control (saltos de línea, tabuladores…). */
    public const NO_CONTROL = '/^[^\p{Cc}]*$/uD';

    public const ENCRYPTION_MIN = 12;

    public const SECRET_MAX = 256;

    /**
     * ¿La dirección sirve para ese servicio de S3? Solo un nombre público en minúsculas (se usa siempre con https): ni
     * IP, ni puerto, ni nombres internos, y la de un servicio conocido tiene que ser de ese servicio (0.80.0).
     */
    public static function s3Endpoint(string $provider, ?string $endpoint): bool
    {
        if ($provider === 'aws' || $endpoint === null || $endpoint === '') {
            return $provider === 'aws' && ($endpoint === null || $endpoint === '');
        }
        if (strlen($endpoint) > 253 || $endpoint !== strtolower($endpoint) || preg_match(self::HOST, $endpoint) !== 1
            || preg_match('/\.[a-z][a-z0-9-]*$/D', $endpoint) !== 1
            || preg_match('/\.(localhost|local|internal|localdomain|home\.arpa|lan)$/D', $endpoint) === 1) {
            return false;
        }
        $domain = self::S3_PROVIDERS[$provider] ?? null;

        return $domain === null || preg_match($domain, $endpoint) === 1;
    }
}
