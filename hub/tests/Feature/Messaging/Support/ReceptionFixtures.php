<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

use App\Domain\Messaging\Email\Reception\ReceivingClients;
use App\Domain\Messaging\Support\DnsResolver;
use ArrayObject;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/**
 * Amazon recibiendo correos (0.96.0), sin red: una cuenta de mentira que recuerda lo que se crea en ella, con sus permisos, y el aviso firmado
 * que manda cuando llega uno.
 *
 * @property ArrayObject<int, array<string, mixed>> $asked lo que se le pidió, en orden
 */
trait ReceptionFixtures
{
    public const ACCOUNT = '123456789012';

    /** @var array<string, mixed> la cuenta: bucket, reglas, suscripciones, dominio comprobado y permisos que le faltan a la llave */
    public array $aws = [];

    /** @var list<string>|null */
    public ?array $mxHosts = [];

    public function setUpAmazon(string $domain = 'entra.growth.test'): void
    {
        config(['app.url' => 'https://growth.test', 'igr-messaging.inbound_mail.domain' => $domain, 'igr-messaging.inbound_mail.via' => 'amazon', 'igr-messaging.ses.region' => 'us-east-1',
            'igr-messaging.ses.key' => 'AKIAEJEMPLOEJEMPLO12', 'igr-messaging.ses.secret' => 'un-secreto-de-prueba']);
        $this->aws = ['buckets' => [], 'objects' => [], 'subscriptions' => [], 'sets' => [], 'active' => null, 'verified' => [$domain], 'identities' => [$domain], 'denied' => [], 'confirms' => true, 'errors' => []];
        $this->asked = new ArrayObject;
        Sleep::fake();
        $test = $this;
        app()->instance(ReceivingClients::class, new class(fn (CommandInterface $c): PromiseInterface => $test->amazonAnswers($c)) extends ReceivingClients
        {
            public function __construct(private readonly Closure $answer) {}

            protected function options(string $version): array
            {
                return ['handler' => $this->answer] + parent::options($version);
            }
        });
        $this->fakeMx();
    }

    /** El DNS: a dónde llega el correo de cualquier dominio (`mxHosts`; null = no se pudo mirar). */
    public function fakeMx(): void
    {
        app()->instance(DnsResolver::class, new class(fn (string $name): ?array => $this->mxOf($name)) extends DnsResolver
        {
            public function __construct(private readonly Closure $mx) {}

            public function mx(string $name): ?array
            {
                return ($this->mx)($name);
            }

            public function txt(string $name): array
            {
                return $name === 's1._domainkey.cliente.example' ? [MailKeys::record()] : [];
            }

            public function cname(string $name): array
            {
                return [];
            }
        });
    }

    /** @return list<string>|null */
    public function mxOf(string $name): ?array
    {
        return $this->mxHosts;
    }

    public function amazonAnswers(CommandInterface $cmd): PromiseInterface
    {
        $name = $cmd->getName();
        $in = $cmd->toArray();
        $this->asked[] = ['name' => $name] + $in;
        $fail = fn (string $code, int $status = 400): PromiseInterface => Create::rejectionFor(new AwsException($code, $cmd, ['code' => $code !== '' ? $code : null, 'message' => $code, 'response' => new Response($status)]));
        if (isset($this->aws['errors'][$name])) {
            return $fail(...$this->aws['errors'][$name]);
        }
        $denied = $this->aws['denied'];
        if (in_array($name, $denied, true)) {
            // Cada servicio lo dice a su manera, y a un HEAD Amazon le responde sin nada escrito.
            return match (true) {
                str_starts_with($name, 'Head') => $fail('', 403),
                in_array($name, ['CreateTopic', 'SetTopicAttributes', 'Subscribe', 'ListSubscriptionsByTopic'], true) => $fail('AuthorizationError', 403),
                in_array($name, ['GetEmailIdentity', 'CreateEmailIdentity'], true) => $fail('AccessDeniedException', 403),
                default => $fail('AccessDenied', 403),
            };
        }
        $ok = fn (array $data = []): PromiseInterface => Create::promiseFor(new Result($data));
        $missing = fn (): PromiseInterface => isset($this->aws['buckets'][$in['Bucket'] ?? '']) ? $fail('NoSuchKey', 404) : $fail('NoSuchBucket', 404);

        switch ($name) {
            case 'GetCallerIdentity':
                return $ok(['Account' => self::ACCOUNT]);
            case 'GetEmailIdentity':
                return in_array($in['EmailIdentity'], $this->aws['identities'], true)
                    ? $ok(['VerifiedForSendingStatus' => in_array($in['EmailIdentity'], $this->aws['verified'], true), 'DkimAttributes' => ['Tokens' => ['aaa', 'bbb', 'ccc']]]) : $fail('NotFoundException', 404);
            case 'CreateEmailIdentity':
                $this->aws['identities'][] = $in['EmailIdentity'];

                return $ok(['VerifiedForSendingStatus' => false, 'DkimAttributes' => ['Tokens' => ['aaa', 'bbb', 'ccc']]]);
            case 'HeadBucket':
                return isset($this->aws['buckets'][$in['Bucket']]) ? $ok() : $fail('NotFound', 404);
            case 'CreateBucket':
                if (isset($this->aws['buckets'][$in['Bucket']])) {
                    return $fail('BucketAlreadyOwnedByYou', 409);
                }
                $this->aws['buckets'][$in['Bucket']] = $in;

                return $ok();
            case 'GetObject':
                $body = $this->aws['objects'][$in['Key']] ?? null;

                return $body === null ? $missing() : $ok(['Body' => isset($in['Range']) ? substr($body, 0, 262144) : $body, 'ContentLength' => strlen($body)]);
            case 'HeadObject':
                $body = $this->aws['objects'][$in['Key']] ?? null;

                return $body === null ? $fail('NotFound', 404) : $ok(['ContentLength' => $this->aws['sizes'][$in['Key']] ?? strlen($body)]);
            case 'DeleteObject':
                unset($this->aws['objects'][$in['Key']]);

                return $ok();
            case 'ListObjectsV2':
                return $ok(['Contents' => array_map(fn (string $k): array => ['Key' => $k, 'LastModified' => $this->aws['ages'][$k] ?? now()->subHours(2)->toIso8601String()], array_keys($this->aws['objects']))]);
            case 'CreateTopic':
                return $ok(['TopicArn' => 'arn:aws:sns:us-east-1:'.self::ACCOUNT.':'.$in['Name']]);
            case 'Subscribe':
                $this->aws['subscriptions'][] = ['TopicArn' => $in['TopicArn'], 'Endpoint' => $in['Endpoint'], 'SubscriptionArn' => $this->aws['confirms'] ? $in['TopicArn'].':una' : 'PendingConfirmation'];

                return $ok(['SubscriptionArn' => $in['TopicArn'].':una']);
            case 'ListSubscriptionsByTopic':
                return $ok(['Subscriptions' => array_values(array_filter($this->aws['subscriptions'], fn (array $s): bool => $s['TopicArn'] === $in['TopicArn']))]);
            case 'DescribeActiveReceiptRuleSet':
                $active = $this->aws['active'];

                return $ok($active === null ? [] : ['Metadata' => ['Name' => $active], 'Rules' => $this->aws['sets'][$active]]);
            case 'CreateReceiptRuleSet':
                if (isset($this->aws['sets'][$in['RuleSetName']])) {
                    return $fail('AlreadyExists');
                }
                $this->aws['sets'][$in['RuleSetName']] = [];

                return $ok();
            case 'CreateReceiptRule':
                if (in_array($in['Rule']['Name'], array_column($this->aws['sets'][$in['RuleSetName']], 'Name'), true)) {
                    return $fail('AlreadyExists');
                }
                array_unshift($this->aws['sets'][$in['RuleSetName']], $in['Rule']); // sin decir después de cuál, va de primera

                return $ok();
            case 'UpdateReceiptRule':
                $this->aws['sets'][$in['RuleSetName']] = array_map(fn (array $r): array => $r['Name'] === $in['Rule']['Name'] ? $in['Rule'] : $r, $this->aws['sets'][$in['RuleSetName']]);

                return $ok();
            case 'SetActiveReceiptRuleSet':
                $this->aws['active'] = $in['RuleSetName'];

                return $ok();
        }

        return $ok();
    }

    /** @return list<string> */
    public function askedNames(): array
    {
        return array_values(array_column($this->asked->getArrayCopy(), 'name'));
    }

    /**
     * El aviso de Amazon de que llegó un correo, firmado.
     *
     * @param  array<string, mixed>  $receipt
     * @param  array<string, mixed>  $over  lo que cambia en el sobre de SNS
     */
    public function amazonNotice(string $key, string $recipient, array $receipt = [], array $over = [], array $common = []): TestResponse
    {
        $pass = ['status' => 'PASS'];

        return $this->sns($over + ['Type' => 'Notification', 'Subject' => 'Amazon SES Email Receipt Notification', 'Message' => (string) json_encode(['notificationType' => 'Received',
            'mail' => ['messageId' => $key, 'source' => 'luisa@cliente.example', 'destination' => [$recipient], 'commonHeaders' => $common],
            'receipt' => $receipt + ['recipients' => [$recipient], 'spamVerdict' => $pass, 'virusVerdict' => $pass, 'spfVerdict' => $pass, 'dkimVerdict' => $pass, 'dmarcVerdict' => $pass]])]);
    }

    /** @param array<string, mixed> $fields */
    public function sns(array $fields, ?callable $after = null): TestResponse
    {
        static $key = null, $pem = null;
        if ($key === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key), null, $key, 1), $pem);
        }
        Http::swap(new Factory);
        Http::fake(['sns.*.amazonaws.com/*' => Http::response($pem)]);
        $msg = $fields + ['MessageId' => 'sns-1', 'Timestamp' => now()->toIso8601String(), 'TopicArn' => (string) config('igr-messaging.inbound_mail.topic_arn'), 'SignatureVersion' => '1',
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-0123456789abcdef0123456789abcdef.pem'];
        $data = '';
        foreach ($msg['Type'] === 'Notification' ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'] : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'] as $f) {
            $data .= isset($msg[$f]) ? $f."\n".$msg[$f]."\n" : '';
        }
        openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA1);
        $msg['Signature'] = base64_encode($signature);
        $msg = $after !== null ? $after($msg) : $msg;

        return $this->call('POST', '/webhooks/ses/inbound', [], [], [], ['CONTENT_TYPE' => 'text/plain'], (string) json_encode($msg));
    }
}
