<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Reception;

use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\Sns\SnsClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * «Preparar ahora»: deja a Amazon SES recibiendo los correos de la plataforma (0.96.0, docs/diseno/correo-que-entra.md §6), sin que nadie
 * abra su consola. Se puede repetir las veces que sea: lo que ya está bien no se toca y lo que falta se crea.
 *
 * Por pasos, cada uno con lo que pasó (`ok` ya estaba, `done` lo hizo ahora, `missing` falta algo que pone una persona, `error`, `waiting`
 * depende de otro). Los que no dependen entre sí se intentan todos aunque uno falle: así se dicen de una vez todos los permisos que faltan.
 *
 * Lo ajeno no se toca. Amazon tiene **un** conjunto de reglas activo por región: si hay uno con reglas de otra cosa, la nuestra se agrega ahí
 * (de primera, sin «Stop»: las demás siguen en su orden y también ven lo que les toca). Nunca se activa otro en su lugar.
 */
class ReceivingSetup
{
    public const CACHE_KEY = 'igr:mail:setup';

    public const STEPS = ['keys', 'region', 'domain', 'identity', 'bucket', 'topic', 'subscription', 'rule', 'mx'];

    /** Cuántos días deja Amazon un correo si nadie lo recoge. Lo normal es que se borre en segundos. */
    public const KEEP_DAYS = 7;

    /** Nuestro conjunto de reglas, solo si no había ninguno activo. */
    public const RULE_SET = 'igr-mail';

    /** Lo que hay que permitirle a la llave: la política para copiar (`SetupGuideValues`) sale de aquí. */
    public const PERMISSIONS = [
        's3' => ['s3:CreateBucket', 's3:ListBucket', 's3:PutBucketPublicAccessBlock', 's3:PutLifecycleConfiguration', 's3:PutBucketPolicy', 's3:GetObject', 's3:DeleteObject'],
        'sns' => ['sns:CreateTopic', 'sns:SetTopicAttributes', 'sns:Subscribe', 'sns:ListSubscriptionsByTopic'],
        'ses' => ['ses:GetEmailIdentity', 'ses:CreateEmailIdentity', 'ses:DescribeActiveReceiptRuleSet', 'ses:CreateReceiptRuleSet', 'ses:SetActiveReceiptRuleSet', 'ses:CreateReceiptRule', 'ses:UpdateReceiptRule'],
    ];

    /** Operación del API → el permiso que pide. */
    private const IAM = [
        'HeadBucket' => 's3:ListBucket', 'CreateBucket' => 's3:CreateBucket', 'PutPublicAccessBlock' => 's3:PutBucketPublicAccessBlock',
        'PutBucketLifecycleConfiguration' => 's3:PutLifecycleConfiguration', 'PutBucketPolicy' => 's3:PutBucketPolicy', 'GetObject' => 's3:GetObject', 'DeleteObject' => 's3:DeleteObject',
        'CreateTopic' => 'sns:CreateTopic', 'SetTopicAttributes' => 'sns:SetTopicAttributes', 'Subscribe' => 'sns:Subscribe', 'ListSubscriptionsByTopic' => 'sns:ListSubscriptionsByTopic',
        'GetEmailIdentity' => 'ses:GetEmailIdentity', 'CreateEmailIdentity' => 'ses:CreateEmailIdentity', 'DescribeActiveReceiptRuleSet' => 'ses:DescribeActiveReceiptRuleSet',
        'CreateReceiptRuleSet' => 'ses:CreateReceiptRuleSet', 'SetActiveReceiptRuleSet' => 'ses:SetActiveReceiptRuleSet', 'CreateReceiptRule' => 'ses:CreateReceiptRule', 'UpdateReceiptRule' => 'ses:UpdateReceiptRule',
    ];

    private const DENIED = ['AccessDenied', 'AccessDeniedException', 'AuthorizationError', 'NotAuthorized', 'UnauthorizedOperation', '403', 'Forbidden'];

    private const BAD_KEYS = ['InvalidClientTokenId', 'SignatureDoesNotMatch', 'InvalidAccessKeyId', 'UnrecognizedClientException', 'IncompleteSignature'];

    /** Lo que espera SNS entre un intento y el siguiente si no contestamos: casi una hora, para que una actualización no pierda correos. */
    private const RETRIES = '{"healthyRetryPolicy":{"minDelayTarget":20,"maxDelayTarget":300,"numRetries":15,"numMaxDelayRetries":8,"numMinDelayRetries":2,"numNoDelayRetries":0,"backoffFunction":"exponential"}}';

    /** @var array<string, array{key: string, status: string, detail: string, permission: string|null, records: list<array{type: string, name: string, value: string}>}> */
    private array $steps = [];

    public function __construct(private readonly ReceivingClients $clients) {}

    /**
     * @return array{status: 'ready'|'incomplete', steps: list<array{key: string, status: string, detail: string, permission: string|null, records: list<array{type: string, name: string, value: string}>}>,
     *     permissions: list<string>, domain: string|null, region: string, changed: bool, checked_at: string}
     */
    public function ensure(): array
    {
        $this->steps = [];
        $domain = Mailboxes::domain();
        $region = Reception::region();
        $mx = $this->before($domain, $region);
        $account = $mx !== null ? $this->account() : null;
        if ($domain !== null && $mx !== null && $account !== null) {
            $this->identity($domain);
            $bucket = $this->bucket($account, $region);
            $topic = $this->topic($account);
            $this->subscription($topic);
            $this->rule($domain, $bucket, $topic);
            $this->mx($domain, $region, $mx);
        }
        $steps = [];
        foreach (self::STEPS as $key) {
            $steps[] = $this->steps[$key] ?? $this->step($key, 'waiting', __('Se revisa cuando lo de arriba esté listo.'));
        }
        $ready = array_filter($steps, fn (array $s): bool => ! in_array($s['status'], ['ok', 'done'], true)) === [];
        $out = ['status' => $ready ? 'ready' : 'incomplete', 'steps' => $steps, 'permissions' => array_values(array_unique(array_filter(array_column($steps, 'permission')))),
            'domain' => $domain, 'region' => $region, 'changed' => in_array('done', array_column($steps, 'status'), true), 'checked_at' => now()->toIso8601String()];
        if ($ready) {
            Reception::open();
        }
        Cache::forever(self::CACHE_KEY, $out);

        return $out;
    }

    /**
     * El último resultado, si es del dominio y la región de ahora.
     *
     * @return array<string, mixed>|null
     */
    public static function lastResult(): ?array
    {
        $value = Cache::get(self::CACHE_KEY);

        return is_array($value) && ($value['domain'] ?? null) === Mailboxes::domain() && ($value['region'] ?? null) === Reception::region() ? $value : null;
    }

    /** Lo que se mira antes de crear nada en Amazon. null si no se puede seguir. */
    private function before(?string $domain, string $region): ?MailExchange
    {
        if (! $this->clients->configured()) {
            $this->step('keys', 'missing', __('Falta la llave de Amazon SES de la plataforma. Ponla en Plataforma → Ajustes → Amazon SES: aquí se usa la misma.'));

            return null;
        }
        if (! Reception::receivesIn($region)) {
            $this->step('region', 'missing', $region === ''
                ? __('Falta la región de Amazon. Elígela en «Región donde se recibe».')
                : __('En la región :region Amazon envía correos, pero no los recibe. Elige otra en «Región donde se recibe»: puede ser distinta de la que usas para enviar.', ['region' => $region]));

            return null;
        }
        $this->step('region', 'ok', __('Amazon recibe correos en :region.', ['region' => $region]));
        if ($domain === null) {
            $this->step('domain', 'missing', __('Escribe el subdominio donde se van a recibir y guárdalo.'));

            return null;
        }
        $problem = Reception::problemWith($domain);
        if ($problem !== null) {
            $this->step('domain', 'missing', $problem);

            return null;
        }
        $mx = MailExchange::of($domain, $region);
        if ($mx->state === MailExchange::UNKNOWN) {
            $this->step('domain', 'error', __('No pudimos mirar si :domain ya recibe correo en otra parte. No tocamos nada: vuelve a intentar en un momento.', ['domain' => $domain]));

            return null;
        }
        if ($mx->state === MailExchange::ELSEWHERE) {
            $this->step('domain', 'missing', self::takenText($domain, $mx->hosts));

            return null;
        }
        $this->step('domain', 'ok', __(':domain está libre para recibir.', ['domain' => $domain]));

        return $mx;
    }

    /** @param list<string> $hosts */
    public static function takenText(string $domain, array $hosts): string
    {
        return __(':domain ya recibe correo en otra parte (:host). Si seguimos, a quien lo usa dejaría de llegarle. Usa un subdominio nuevo, por ejemplo :suggested.',
            ['domain' => $domain, 'host' => $hosts[0] ?? '', 'suggested' => Reception::suggestedDomain() ?? 'entra.'.$domain]);
    }

    /** El número de la cuenta de Amazon: con él, lo que se cree solo lo puede usar ella. */
    private function account(): ?string
    {
        try {
            $account = (string) $this->clients->account()->getCallerIdentity()['Account'];
            $this->step('keys', 'ok', __('La llave de Amazon SES sirve.'));

            return $account;
        } catch (Throwable $e) {
            $this->steps['keys'] = $this->failed('keys', $e);

            return null;
        }
    }

    /** Amazon solo recibe para un dominio que se comprobó. Si el dominio principal ya lo está, sirve para sus subdominios. */
    private function identity(string $domain): void
    {
        $this->attempt('identity', function () use ($domain): void {
            $client = $this->clients->identities();
            $found = null;
            for ($name = $domain; substr_count($name, '.') >= 1; $name = substr($name, (int) strpos($name, '.') + 1)) {
                try {
                    $identity = $client->getEmailIdentity(['EmailIdentity' => $name]);
                } catch (AwsException $e) {
                    if ($e->getAwsErrorCode() === 'NotFoundException') {
                        continue;
                    }
                    throw $e;
                }
                if (($identity['VerifiedForSendingStatus'] ?? false) === true) {
                    $this->step('identity', 'ok', $name === $domain ? __('Amazon ya comprobó :domain.', ['domain' => $domain])
                        : __('Amazon ya comprobó :parent, y eso incluye a :domain.', ['parent' => $name, 'domain' => $domain]));

                    return;
                }
                $found = $name === $domain ? $identity : $found;
            }
            $new = $found === null;
            $identity = $found ?? $client->createEmailIdentity(['EmailIdentity' => $domain]);
            $records = array_map(fn (string $t): array => ['type' => 'CNAME', 'name' => $t.'._domainkey.'.$domain, 'value' => $t.'.dkim.amazonses.com'],
                array_values(array_map('strval', (array) ($identity['DkimAttributes']['Tokens'] ?? []))));
            $this->step('identity', 'missing', $new
                ? __('Le pedimos a Amazon que compruebe :domain. Pon estos registros en su DNS; Amazon los ve solo y puede tardar unos minutos.', ['domain' => $domain])
                : __('Amazon todavía no ve estos registros de :domain. Si ya los pusiste, espera unos minutos y vuelve a revisar.', ['domain' => $domain]), records: $records);
        });
    }

    /** El sitio donde Amazon los deja: privado, solo él escribe y se vacía solo. */
    private function bucket(string $account, string $region): ?string
    {
        $bucket = Reception::name($account);
        $mine = ['Bucket' => $bucket, 'ExpectedBucketOwner' => $account];

        return $this->attempt('bucket', function () use ($bucket, $mine, $account, $region): string {
            $client = $this->clients->storage();
            $new = false;
            try {
                $client->headBucket($mine);
            } catch (AwsException $e) {
                // 404: no existe. 403: no se puede mirar (falta el permiso) o es de otra cuenta; al crearlo se sabe cuál de las dos.
                $new = $this->createBucket($bucket, $region, $e);
            }
            $client->putPublicAccessBlock($mine + ['PublicAccessBlockConfiguration' => ['BlockPublicAcls' => true, 'IgnorePublicAcls' => true, 'BlockPublicPolicy' => true, 'RestrictPublicBuckets' => true]]);
            $client->putBucketLifecycleConfiguration($mine + ['LifecycleConfiguration' => ['Rules' => [['ID' => 'igr-borrar', 'Status' => 'Enabled', 'Filter' => ['Prefix' => ''],
                'Expiration' => ['Days' => self::KEEP_DAYS]]]]]);
            $client->putBucketPolicy($mine + ['Policy' => self::json(['Version' => '2012-10-17', 'Statement' => [['Sid' => 'IgrSoloAmazonSes', 'Effect' => 'Allow',
                'Principal' => ['Service' => 'ses.amazonaws.com'], 'Action' => 's3:PutObject', 'Resource' => "arn:aws:s3:::{$bucket}/*", 'Condition' => ['StringEquals' => ['AWS:SourceAccount' => $account]]]]])]);
            // Leer y borrar es lo que se hace con cada correo: se prueba con uno que no existe.
            try {
                $client->getObject($mine + ['Key' => 'prueba-de-permisos']);
            } catch (AwsException $e) {
                if (! in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound', '404'], true)) {
                    throw $e;
                }
            }
            $client->deleteObject($mine + ['Key' => 'prueba-de-permisos']);
            Reception::remember(['bucket' => $bucket]);
            $this->step('bucket', $new ? 'done' : 'ok', $new
                ? __('Creamos el sitio donde Amazon deja cada correo (:bucket). Los recogemos enseguida y, si algo falla, se borran a los :days días.', ['bucket' => $bucket, 'days' => self::KEEP_DAYS])
                : __('El sitio donde Amazon deja cada correo está listo (:bucket).', ['bucket' => $bucket]));

            return $bucket;
        });
    }

    private function createBucket(string $bucket, string $region, AwsException $looked): bool
    {
        try {
            // @phpstan-ignore argument.type (la región ya es una de `Reception::REGIONS`)
            $this->clients->storage()->createBucket(['Bucket' => $bucket] + ($region === 'us-east-1' ? [] : ['CreateBucketConfiguration' => ['LocationConstraint' => $region]]));

            return true;
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() === 'BucketAlreadyOwnedByYou') {
                // Era nuestro y no se podía mirar: sin ese permiso no se recogen los que se queden (`igr:mail:sweep`).
                throw_if($looked->getStatusCode() === 403, $looked);

                return false;
            }
            throw $e;
        }
    }

    /** Por donde Amazon avisa que llegó uno. */
    private function topic(string $account): ?string
    {
        return $this->attempt('topic', function () use ($account): string {
            $client = $this->clients->topics();
            $before = Reception::topic();
            $arn = (string) $client->createTopic(['Name' => Reception::name($account)])['TopicArn'];
            $client->setTopicAttributes(['TopicArn' => $arn, 'AttributeName' => 'Policy', 'AttributeValue' => self::json(['Version' => '2012-10-17', 'Statement' => [
                ['Sid' => 'IgrElDueno', 'Effect' => 'Allow', 'Principal' => ['AWS' => "arn:aws:iam::{$account}:root"], 'Resource' => $arn,
                    'Action' => ['sns:GetTopicAttributes', 'sns:SetTopicAttributes', 'sns:AddPermission', 'sns:RemovePermission', 'sns:DeleteTopic', 'sns:Subscribe', 'sns:ListSubscriptionsByTopic', 'sns:Publish']],
                ['Sid' => 'IgrSoloAmazonSes', 'Effect' => 'Allow', 'Principal' => ['Service' => 'ses.amazonaws.com'], 'Resource' => $arn, 'Action' => 'sns:Publish',
                    'Condition' => ['StringEquals' => ['AWS:SourceAccount' => $account]]]]])]);
            Reception::remember(['topic_arn' => $arn]); // antes de suscribirse: Amazon pide confirmar en ese mismo segundo
            $this->step('topic', $before === $arn ? 'ok' : 'done', $before === $arn ? __('El tema de avisos está listo.') : __('Creamos el tema por el que Amazon avisa que llegó un correo.'));

            return $arn;
        });
    }

    private function subscription(?string $topic): void
    {
        if ($topic === null) {
            return;
        }
        $url = Reception::webhookUrl();
        if (! str_starts_with($url, 'https://')) {
            $this->step('subscription', 'missing', __('Amazon solo avisa a una dirección pública con https, y la del panel es :url.', ['url' => $url]));

            return;
        }
        $this->attempt('subscription', function () use ($topic, $url): void {
            $client = $this->clients->topics();
            if ($this->subscribed($client, $topic, $url)) {
                $this->step('subscription', 'ok', __('Amazon nos avisa apenas llega un correo.'));

                return;
            }
            $what = ['TopicArn' => $topic, 'Protocol' => 'https', 'Endpoint' => $url, 'ReturnSubscriptionArn' => true];
            try {
                $client->subscribe($what + ['Attributes' => ['DeliveryPolicy' => self::RETRIES]]);
            } catch (AwsException $e) {
                if (! in_array($e->getAwsErrorCode(), ['InvalidParameter', 'InvalidParameterException'], true)) {
                    throw $e;
                }
                $client->subscribe($what); // sin los reintentos largos también sirve: lo que se quede se recoge después
            }
            for ($wait = 0; $wait < 4; $wait++) {
                Sleep::for(1500)->milliseconds();
                if ($this->subscribed($client, $topic, $url)) {
                    $this->step('subscription', 'done', __('Le dijimos a Amazon a dónde avisar cuando llegue un correo.'));

                    return;
                }
            }
            $this->step('subscription', 'missing', __('Amazon está confirmando la dirección a la que avisa (:url). Espera un minuto y vuelve a revisar. Si sigue igual, revisa que esa dirección se pueda abrir desde afuera.', ['url' => $url]));
        });
    }

    /** @phpstan-impure cambia mientras Amazon confirma */
    private function subscribed(SnsClient $client, string $topic, string $url): bool
    {
        $token = null;
        do {
            $page = $client->listSubscriptionsByTopic(['TopicArn' => $topic] + ($token !== null ? ['NextToken' => $token] : []));
            foreach ((array) ($page['Subscriptions'] ?? []) as $one) {
                if (is_array($one) && ($one['Endpoint'] ?? null) === $url && str_starts_with((string) ($one['SubscriptionArn'] ?? ''), 'arn:')) {
                    return true;
                }
            }
            $token = is_string($page['NextToken'] ?? null) && $page['NextToken'] !== '' ? $page['NextToken'] : null;
        } while ($token !== null);

        return false;
    }

    /** Solo nuestra regla, y solo para nuestro dominio. */
    private function rule(string $domain, ?string $bucket, ?string $topic): void
    {
        $this->attempt('rule', function () use ($domain, $bucket, $topic): void {
            $client = $this->clients->rules();
            $active = $client->describeActiveReceiptRuleSet();
            $set = (string) ($active['Metadata']['Name'] ?? '');
            if ($bucket === null || $topic === null) {
                return; // el permiso de mirar ya se probó; falta lo de arriba
            }
            $wanted = ['Name' => Reception::name(), 'Enabled' => true, 'TlsPolicy' => 'Optional', 'Recipients' => [$domain], 'ScanEnabled' => true,
                'Actions' => [['S3Action' => ['BucketName' => $bucket, 'TopicArn' => $topic]]]];
            if ($set === '') {
                $this->unlessExists(fn () => $client->createReceiptRuleSet(['RuleSetName' => self::RULE_SET]));
                $this->unlessExists(fn () => $client->createReceiptRule(['RuleSetName' => self::RULE_SET, 'Rule' => $wanted]))
                    || $client->updateReceiptRule(['RuleSetName' => self::RULE_SET, 'Rule' => $wanted]);
                $client->setActiveReceiptRuleSet(['RuleSetName' => self::RULE_SET]);
                $this->step('rule', 'done', __('Le dijimos a Amazon que reciba los correos de :domain.', ['domain' => $domain]));

                return;
            }
            $rules = array_filter((array) ($active['Rules'] ?? []), 'is_array');
            $mine = array_values(array_filter($rules, fn (array $r): bool => ($r['Name'] ?? null) === $wanted['Name']))[0] ?? null;
            $others = count($rules) - ($mine !== null ? 1 : 0);
            if ($mine !== null && self::same($mine, $wanted)) {
                $this->step('rule', 'ok', __('Amazon recibe los correos de :domain.', ['domain' => $domain]));

                return;
            }
            $mine !== null ? $client->updateReceiptRule(['RuleSetName' => $set, 'Rule' => $wanted]) : $client->createReceiptRule(['RuleSetName' => $set, 'Rule' => $wanted]);
            $this->step('rule', 'done', $others > 0 && $mine === null
                ? trans_choice('{1} Le dijimos a Amazon que reciba los correos de :domain. Agregamos nuestra regla a «:set», que ya tenías activo con otra: esa quedó igual.|[2,*] Le dijimos a Amazon que reciba los correos de :domain. Agregamos nuestra regla a «:set», que ya tenías activo con otras :count: esas quedaron igual.', $others, ['domain' => $domain, 'set' => $set])
                : __('Le dijimos a Amazon que reciba los correos de :domain.', ['domain' => $domain]));
        });
    }

    /** @param callable(): mixed $create */
    private function unlessExists(callable $create): bool
    {
        try {
            $create();

            return true;
        } catch (AwsException $e) {
            if (in_array($e->getAwsErrorCode(), ['AlreadyExists', 'AlreadyExistsException'], true)) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * @param  array<mixed>  $rule
     * @param  array<string, mixed>  $wanted
     */
    private static function same(array $rule, array $wanted): bool
    {
        $actions = array_values((array) ($rule['Actions'] ?? []));
        $action = (array) ($actions[0]['S3Action'] ?? []);
        $want = (array) ($wanted['Actions'][0]['S3Action'] ?? []);

        return ($rule['Enabled'] ?? false) === true && ($rule['ScanEnabled'] ?? false) === true && array_values((array) ($rule['Recipients'] ?? [])) === $wanted['Recipients']
            && count($actions) === 1 && ($action['BucketName'] ?? null) === $want['BucketName'] && ($action['TopicArn'] ?? null) === $want['TopicArn'] && ($action['ObjectKeyPrefix'] ?? '') === '';
    }

    /** El registro que pone la persona, y si ya se ve. */
    private function mx(string $domain, string $region, MailExchange $mx): void
    {
        $record = ['type' => 'MX', 'name' => $domain, 'value' => '10 '.Reception::mxHost($region)];
        match ($mx->state) {
            MailExchange::HERE => $this->step('mx', 'ok', __('El registro MX de :domain ya apunta a Amazon.', ['domain' => $domain])),
            MailExchange::OTHER_REGION => $this->step('mx', 'missing', __('El registro MX de :domain apunta a Amazon, pero en otra región (:host). Cámbialo por este:', ['domain' => $domain, 'host' => $mx->hosts[0]]), records: [$record]),
            default => $this->step('mx', 'missing', __('Falta el registro MX. Ponlo en el DNS de :domain; puede tardar unos minutos en verse.', ['domain' => $domain]), records: [$record]),
        };
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T|null
     */
    private function attempt(string $key, callable $do): mixed
    {
        try {
            return $do();
        } catch (Throwable $e) {
            $this->steps[$key] = $this->failed($key, $e);

            return null;
        }
    }

    /** @return array{key: string, status: string, detail: string, permission: string|null, records: list<array{type: string, name: string, value: string}>} */
    private function failed(string $key, Throwable $e): array
    {
        if ($e instanceof CredentialsException) {
            return $this->step($key, 'missing', __('La llave de Amazon SES de la plataforma no sirve. Cámbiala en Plataforma → Ajustes → Amazon SES.'));
        }
        if (! $e instanceof AwsException) {
            report($e);

            return $this->step($key, 'error', __('Algo falló de nuestro lado al preparar esto. Vuelve a intentar.'));
        }
        $code = (string) $e->getAwsErrorCode();
        $operation = $e->getCommand()->getName();
        Log::warning('igr.mail.setup_failed', ['operation' => $operation, 'code' => $code]);
        if (in_array($code, self::BAD_KEYS, true)) {
            return $this->step($key, 'missing', __('Amazon no reconoce la llave de la plataforma. Cámbiala en Plataforma → Ajustes → Amazon SES.'));
        }
        $permission = self::IAM[$operation] ?? null;
        if ($permission !== null && (in_array($code, self::DENIED, true) || ($code === '' && $e->getStatusCode() === 403))) {
            return $this->step($key, 'missing', __('A la llave de Amazon le falta el permiso :permission. Agrégalo a la política de su usuario en IAM: abajo está completa para copiar.', ['permission' => $permission]), $permission);
        }
        if ($e->isConnectionError() || ($e->getStatusCode() ?? 500) >= 500) {
            return $this->step($key, 'error', __('Amazon no respondió. Vuelve a intentar en un momento.'));
        }

        return $this->step($key, 'error', $code === 'BucketAlreadyExists'
            ? __('Otra cuenta de Amazon ya usa el nombre que le tocaba a este sitio. Cambia el subdominio y vuelve a intentar.')
            : __('Amazon respondió: :error', ['error' => $e->getAwsErrorMessage() ?: $code]));
    }

    /**
     * @param  list<array{type: string, name: string, value: string}>  $records
     * @return array{key: string, status: string, detail: string, permission: string|null, records: list<array{type: string, name: string, value: string}>}
     */
    private function step(string $key, string $status, string $detail, ?string $permission = null, array $records = []): array
    {
        return $this->steps[$key] = ['key' => $key, 'status' => $status, 'detail' => $detail, 'permission' => $permission, 'records' => $records];
    }

    /** @param array<string, mixed> $policy */
    private static function json(array $policy): string
    {
        return (string) json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
