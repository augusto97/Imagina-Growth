<?php

declare(strict_types=1);

namespace App\Domain\Billing\Platform;

use App\Domain\Backups\Support\BackupHealth;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\RejectedKeys;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Inbox\Queries\ChatSpeed;
use App\Domain\Inbox\Understanding\Transcription\ApiTranscriber;
use App\Domain\Inbox\Understanding\Transcription\LocalTranscriber;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiHealth;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\AiProviderError;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailSilence;
use App\Domain\Messaging\Email\Reception\MailDoor;
use App\Domain\Messaging\Email\Reception\ReceivingSetup;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\SesClientFactory;
use App\Domain\Messaging\Support\SesEventSetup;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteSignatures;
use App\Domain\Workspaces\Models\User;
use App\Support\Hmac\RequestSignature;
use App\Support\Money\ExchangeRates;
use App\Support\Money\UpdateExchangeRates;
use App\Support\Monitor\ServerLoad;
use App\Support\Monitor\SystemProbe;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Diagnóstico de la instalación (F3, F15): qué falta configurar y cómo arreglarlo. Lo usan `igr:doctor` y la
 * pestaña «Instalación» de Plataforma. Solo lee: no cambia nada ni muestra secretos (dice si están, nunca su valor).
 */
final class InstallationDoctor
{
    /** Clave de caché que el scheduler renueva cada minuto. */
    public const SCHEDULER_HEARTBEAT = 'igr:scheduler:heartbeat';

    public function __construct(private readonly SystemProbe $probe, private readonly SesClientFactory $ses, private readonly BackupHealth $backups) {}

    /** @return list<DoctorCheck> */
    public function run(): array
    {
        return [
            ...$this->installation(),
            ...$this->services(),
            ...$this->email(),
            ...$this->whatsapp(),
            ...$this->integrations(),
            ...$this->data(),
        ];
    }

    /**
     * error si algo impide funcionar, warning si falta algo prometido, si no ok.
     *
     * @param  list<DoctorCheck>  $checks
     */
    public static function overall(array $checks): string
    {
        $statuses = array_map(fn (DoctorCheck $c) => $c->status, $checks);

        return in_array(DoctorCheck::ERROR, $statuses, true) ? DoctorCheck::ERROR : (in_array(DoctorCheck::WARNING, $statuses, true) ? DoctorCheck::WARNING : DoctorCheck::OK);
    }

    /** @return list<DoctorCheck> */
    private function installation(): array
    {
        $production = app()->environment('production');
        $checks = [];
        $checks[] = (string) config('app.key') === ''
            ? new DoctorCheck('app.key', 'installation', DoctorCheck::ERROR, __('Falta la llave de la aplicación'), __('Sin APP_KEY no se pueden cifrar sesiones ni datos. La crea el instalador una sola vez y no se cambia: vuelve a correr el instalador en el servidor (no pisa lo que ya existe).'))
            : new DoctorCheck('app.key', 'installation', DoctorCheck::OK, __('Llave de la aplicación configurada'));
        $checks[] = (string) config('igr.blind_index_key') === ''
            ? new DoctorCheck('app.blind_index', 'installation', DoctorCheck::ERROR, __('Falta la llave de búsqueda de datos cifrados'), __('Sin IGR_BLIND_INDEX_KEY no se pueden buscar contactos por correo o teléfono. La crea el instalador una sola vez y no se cambia.'))
            : new DoctorCheck('app.blind_index', 'installation', DoctorCheck::OK, __('Llave de búsqueda de datos cifrados configurada'));
        if ($production && (bool) config('app.debug')) {
            $checks[] = new DoctorCheck('app.debug', 'installation', DoctorCheck::ERROR, __('El modo de depuración está prendido en producción'), __('Con APP_DEBUG=true los errores muestran datos internos. Pon APP_DEBUG=false en el .env.'));
        }
        $url = (string) config('app.url');
        $checks[] = $production && ! str_starts_with($url, 'https://')
            ? new DoctorCheck('app.url', 'installation', DoctorCheck::WARNING, __('La dirección del panel no usa HTTPS'), __('APP_URL debe ser la dirección pública con https:// (los enlaces de invitación y de recuperación de contraseña salen de ahí).'))
            : new DoctorCheck('app.url', 'installation', DoctorCheck::OK, __('Dirección del panel: :url', ['url' => $url]));
        $checks[] = (string) config('igr.health.token') === ''
            ? new DoctorCheck('app.health_token', 'installation', DoctorCheck::INFO, __('El detalle de /health solo se ve desde el servidor'), __('Para ver el detalle desde un monitor externo, genera el token en Plataforma → Ajustes → Registro y seguridad y envíalo en el encabezado X-IGR-Health-Token. Sin token, en público solo responde si está bien o no.'), [], DoctorCheck::settings('security'))
            : new DoctorCheck('app.health_token', 'installation', DoctorCheck::OK, __('Token del detalle de /health configurado'));

        return $checks;
    }

    /** @return list<DoctorCheck> */
    private function services(): array
    {
        $checks = [];
        $names = ['mariadb' => 'MariaDB', 'clickhouse' => 'ClickHouse', 'redis' => 'Redis'];
        foreach ($this->probe->dependencies() as $dep => $ok) {
            $name = $names[$dep] ?? $dep;
            $checks[] = $ok
                ? new DoctorCheck("services.{$dep}", 'services', DoctorCheck::OK, __(':name responde', ['name' => $name]))
                : new DoctorCheck("services.{$dep}", 'services', DoctorCheck::ERROR, __(':name no responde', ['name' => $name]), __('Revisa el servicio en el servidor (systemctl status) y los datos de conexión del .env.'));
        }

        $horizon = $this->probe->horizon();
        $checks[] = $horizon === 'running'
            ? new DoctorCheck('services.horizon', 'services', DoctorCheck::OK, __('Las colas están corriendo (Horizon)'))
            : new DoctorCheck('services.horizon', 'services', DoctorCheck::ERROR, $horizon === 'paused' ? __('Las colas están en pausa (Horizon)') : __('Las colas no están corriendo (Horizon)'),
                __('Sin colas no salen mensajes, no avanzan las automatizaciones ni se envían conversiones. En el servidor: sudo systemctl restart growth-horizon.'));

        $heartbeat = Cache::get(self::SCHEDULER_HEARTBEAT);
        $age = is_numeric($heartbeat) ? now()->getTimestamp() - (int) $heartbeat : null;
        $checks[] = $age !== null && $age < 300
            ? new DoctorCheck('services.scheduler', 'services', DoctorCheck::OK, __('Las tareas programadas están corriendo'))
            : new DoctorCheck('services.scheduler', 'services', DoctorCheck::ERROR, __('Las tareas programadas no están corriendo'),
                __('Sin el programador no se detectan carritos abandonados, no salen campañas ni informes. En el servidor: sudo systemctl status growth-scheduler.'));

        $reverb = $this->probe->reverb();
        $checks[] = match ($reverb) {
            true => new DoctorCheck('services.realtime', 'services', DoctorCheck::OK, __('Tiempo real activo: la bandeja se actualiza al instante')),
            false => new DoctorCheck('services.realtime', 'services', DoctorCheck::ERROR, __('El tiempo real no responde (Reverb)'),
                __('Los mensajes nuevos y los cambios de estado tardan hasta un minuto en verse en la bandeja. En el servidor: sudo systemctl restart growth-reverb.')),
            null => new DoctorCheck('services.realtime', 'services', DoctorCheck::WARNING, __('La bandeja no está en tiempo real'),
                __('Sin Reverb la bandeja revisa cada 5 segundos si hay mensajes nuevos. El instalador lo deja listo (servicio growth-reverb y BROADCAST_CONNECTION=reverb en el .env): vuelve a correrlo en el servidor.')),
        };

        $queues = $this->probe->queues();
        $queued = $queues === null ? null : array_sum($queues);
        $max = (int) config('igr-monitor.max_queue_backlog', 10000);
        if ($queued !== null) {
            $checks[] = $queued < $max
                ? new DoctorCheck('services.queue_backlog', 'services', DoctorCheck::OK, __('Colas al día (:n trabajos en espera)', ['n' => number_format($queued, 0, ',', '.')]))
                : new DoctorCheck('services.queue_backlog', 'services', DoctorCheck::WARNING, __('Colas atrasadas: :n trabajos en espera', ['n' => number_format($queued, 0, ',', '.')]),
                    __('El servidor no da abasto. Revisa en Horizon qué cola crece y si un proveedor está fallando.'),
                    array_values(array_map(fn (string $q, int $n) => "{$q}: {$n}", array_keys($queues), $queues)));
        }
        $failed = $this->failedJobs();
        if ($failed !== null) {
            $checks[] = $failed === 0
                ? new DoctorCheck('services.failed_jobs', 'services', DoctorCheck::OK, __('Sin trabajos fallidos en las últimas 24 horas'))
                : new DoctorCheck('services.failed_jobs', 'services', DoctorCheck::WARNING, trans_choice(':n trabajo falló en las últimas 24 horas|:n trabajos fallaron en las últimas 24 horas', $failed, ['n' => $failed]),
                    __('Revísalos en Horizon (/horizon → Trabajos fallidos) y reintenta ahí los que correspondan.'));
        }

        $streams = $this->probe->streams();
        if ($streams !== null) {
            $oldest = max([0, ...array_column($streams, 'oldest_seconds')]);
            $backlog = array_sum(array_map(fn (array $s) => (int) $s['lag'] + (int) $s['pending'], $streams));
            $late = $oldest >= (int) config('igr-monitor.max_stream_age_seconds', 120) || $backlog >= (int) config('igr-monitor.max_stream_lag', 5000);
            $checks[] = $late
                ? new DoctorCheck('services.ingest', 'services', DoctorCheck::WARNING, __('La ingesta va atrasada (:s s)', ['s' => $oldest]), __('Los eventos de los sitios tardan en verse. En el servidor: sudo systemctl status "growth-ingest@*".'))
                : new DoctorCheck('services.ingest', 'services', DoctorCheck::OK, __('La ingesta de eventos está al día'));
        }

        return [...$checks, $this->backups(), ...self::capacity()];
    }

    /** Las copias de seguridad (0.77.0): con la última buena de hace más de 48 horas hay un problema; sin configurar es algo por hacer (0.79.0). */
    private function backups(): DoctorCheck
    {
        $link = 'pestana=backups';
        $problem = $this->backups->problem();
        if ($problem !== null) {
            $text = PlatformAlerts::backups($problem, $this->backups->lastGood());

            return new DoctorCheck('services.backups', 'services', $problem === BackupHealth::MISSING ? DoctorCheck::INFO : DoctorCheck::ERROR, $text['title'], $text['detail'], [], $link);
        }
        if (! $this->backups->configured()) {
            return new DoctorCheck('services.backups', 'services', DoctorCheck::INFO, __('Aquí no se hacen copias de seguridad'), __('Es un entorno de desarrollo.'), [], $link);
        }
        $failed = $this->backups->failed();
        if ($failed !== []) {
            return new DoctorCheck('services.backups', 'services', DoctorCheck::WARNING, in_array('verify', $failed, true) ? __('La prueba de restauración falló') : __('La última copia de seguridad falló'),
                __('La anterior sigue sirviendo. Revisa el motivo en Plataforma → Copias de seguridad.'), [], $link);
        }

        // Una copia sin las llaves se restaura, pero nadie puede leer los datos (0.84.0).
        $keys = $this->backups->keys() ?? ['state' => null, 'readable_at' => null];
        if (in_array($keys['state'], [BackupHealth::KEYS_NOT_ENCRYPTED, BackupHealth::KEYS_FAILED], true)) {
            return new DoctorCheck('services.backups', 'services', DoctorCheck::WARNING, __('A tus copias de seguridad les faltan las llaves de los datos'),
                $keys['state'] === BackupHealth::KEYS_FAILED
                    ? __('La última copia no pudo guardar las llaves. Sin ellas los datos no se pueden leer: revisa el motivo en Plataforma → Copias de seguridad.')
                    : __('El destino no va cifrado, así que las llaves no se suben. Sin ellas los datos no se pueden leer: en Plataforma → Copias de seguridad está cómo guardarlas.'), [], $link);
        }
        $readable = $keys['readable_at'] === null ? '' : __('La última prueba fue el :date: esa copia se puede leer.', [
            'date' => CarbonImmutable::parse($keys['readable_at'])->settings(['locale' => 'es'])->isoFormat('D [de] MMMM')]);

        return new DoctorCheck('services.backups', 'services', DoctorCheck::OK, __('Copias de seguridad al día'), $readable, [], $link);
    }

    /**
     * Si el servidor se queda corto (0.72.0, `ServerLoad`): avisa antes de que los clientes lo noten y dice qué ampliar.
     *
     * @return list<DoctorCheck>
     */
    private static function capacity(): array
    {
        $day = app(ServerLoad::class)->lastDay();
        if ($day === null) {
            return [];
        }
        $size = ['cores' => $day['cores'], 'memory' => number_format($day['memory_mb'] / 1024, 1, ',', '.')];
        $items = [];
        foreach ([
            'busy' => __('Procesador al límite: :n min. Conviene uno con más núcleos.', ['n' => $day['busy']]),
            'low_memory' => __('Memoria casi llena: :n min. Conviene uno con más RAM.', ['n' => $day['low_memory']]),
            'waiting' => __('Respuestas de la IA haciendo fila: :n min. Con más RAM atiende más chats a la vez.', ['n' => $day['waiting']]),
        ] as $what => $text) {
            if ($day[$what] >= ServerLoad::LIMIT_MINUTES) {
                $items[] = $text;
            }
        }

        return [$items === []
            ? new DoctorCheck('services.capacity', 'services', DoctorCheck::OK, __('El servidor da abasto (:cores núcleos y :memory GB; pico de 24 h: procesador :load %, memoria :used %)', $size + ['load' => $day['load_pct'], 'used' => $day['memory_pct']]))
            : new DoctorCheck('services.capacity', 'services', DoctorCheck::WARNING, __('El servidor se está quedando corto (:cores núcleos y :memory GB)', $size),
                __('Pide a tu proveedor ampliar el servidor y reinícialo: la plataforma se ajusta sola al arrancar. Son unos minutos sin servicio, así que hazlo de madrugada. Los pasos están en docs/despliegue.md §10.'), $items)];
    }

    /** @return list<DoctorCheck> */
    private function email(): array
    {
        $checks = [];
        $mailer = (string) config('mail.default');
        $checks[] = in_array($mailer, ['log', 'array'], true)
            ? new DoctorCheck('email.mailer', 'email', DoctorCheck::WARNING, __('El correo del sistema está apagado'),
                __('Con el correo en «:m» no salen las invitaciones, la recuperación de contraseña ni los informes (sí se puede copiar el enlace de invitación). Configúralo en Plataforma → Ajustes → Correo (SMTP o Amazon SES) y prueba con «Enviar correo de prueba».', ['m' => $mailer]), [], DoctorCheck::settings('mail'))
            : new DoctorCheck('email.mailer', 'email', DoctorCheck::OK, __('Correo del sistema configurado (:m)', ['m' => $mailer]));
        if ($mailer === 'ses' && ! $this->ses->configured()) {
            $checks[] = new DoctorCheck('email.mailer_ses', 'email', DoctorCheck::ERROR, __('El correo del sistema usa Amazon SES, pero SES no está configurado'),
                __('Pon la llave y el secreto de AWS en Plataforma → Ajustes → Amazon SES, o elige otra forma de envío en Ajustes → Correo.'), [], DoctorCheck::settings('ses'));
        } elseif ($mailer === 'smtp' && (string) config('mail.mailers.smtp.host') === '') {
            $checks[] = new DoctorCheck('email.mailer_smtp', 'email', DoctorCheck::ERROR, __('Falta el servidor de correo (SMTP)'),
                __('Escribe el servidor, el puerto, el usuario y la contraseña de tu proveedor en Plataforma → Ajustes → Correo.'), [], DoctorCheck::settings('mail'));
        }
        $from = (string) config('mail.from.address');
        if ($from === '' || str_ends_with($from, '@example.com')) {
            $checks[] = new DoctorCheck('email.from', 'email', DoctorCheck::WARNING, __('Falta el remitente del correo del sistema'), __('Escribe el correo y el nombre del remitente, con un dominio verificado, en Plataforma → Ajustes → Correo.'), [], DoctorCheck::settings('mail'));
        }

        if (! $this->ses->configured()) {
            $checks[] = new DoctorCheck('email.ses', 'email', DoctorCheck::INFO, __('Amazon SES no está configurado'),
                __('Los clientes solo pueden enviar correo por su propio SMTP. Para enviar con la cuenta de SES de la plataforma, pon la llave, el secreto y la región de AWS y el tema de SNS en Plataforma → Ajustes → Amazon SES.'), [], DoctorCheck::settings('ses'));
        } else {
            $checks[] = new DoctorCheck('email.ses', 'email', DoctorCheck::OK, __('Amazon SES configurado (configuration set :set)', ['set' => (string) config('igr-messaging.ses.configuration_set')]));
            $topics = array_filter(array_map('trim', explode(',', (string) config('igr-messaging.ses.sns_topic_arn'))));
            $checks[] = $topics === []
                ? new DoctorCheck('email.sns_topic', 'email', DoctorCheck::ERROR, __('Falta el tema de SNS de los eventos de SES'),
                    __('Sin el tema de SNS los avisos de SES (entregas, rebotes y quejas) se rechazan y no se suprimen los correos que rebotan. Pon el ARN del tema en Plataforma → Ajustes → Amazon SES y suscribe :url.', ['url' => rtrim((string) config('app.url'), '/').'/webhooks/ses']), [], DoctorCheck::settings('ses'))
                : new DoctorCheck('email.sns_topic', 'email', DoctorCheck::OK, __('Eventos de SES desde el tema configurado'));
            $checks[] = $this->sesEvents();
        }
        $checks[] = $this->inboundMail();

        return $checks;
    }

    /**
     * Qué tan rápido van los chats en las últimas 24 h, por proveedor (0.10.3, `ChatSpeed`): cuánto tarda el proveedor
     * en avisar de un mensaje, cuánto el servidor en mandarlo y cuánto el proveedor en entregarlo. Si el servidor tarda,
     * es un aviso para revisar las colas; si tarda el proveedor, dice dónde mirar en su panel.
     *
     * @return list<DoctorCheck>
     */
    private function chatSpeed(): array
    {
        try {
            $speed = app(ChatSpeed::class)->lastDay();
        } catch (Throwable) {
            return [];
        }
        $names = ['meta_cloud' => 'WhatsApp oficial', 'imagina_whats' => 'Imagina Whats', 'zender' => 'Zender', 'meta_messenger' => 'Messenger', 'meta_instagram' => 'Instagram', 'twilio' => 'SMS', 'demo' => 'WhatsApp de demostración',
            // 0.58.0 SMS
            'infobip' => 'SMS (Infobip)', 'bulkgate' => 'SMS (BulkGate)'];
        $checks = [];
        foreach ($speed as $provider => $spans) {
            $name = $names[$provider] ?? $provider;
            $items = [];
            foreach (['arrival', 'queue', 'delivery'] as $span) {
                $s = $spans[$span];
                if ($s === null) {
                    continue;
                }
                $values = ['p50' => self::seconds($s['p50']), 'p90' => self::seconds($s['p90']), 'n' => $s['n']];
                $items[] = match ($span) {
                    'arrival' => __('Llegada: el proveedor tarda :p50 en avisar de un mensaje nuevo (:p90 en el 90 % de los casos; :n mensajes).', $values),
                    'queue' => __('Salida: el servidor tarda :p50 en entregarle tu respuesta al proveedor (:p90 en el 90 %; :n mensajes).', $values),
                    default => __('Entrega: el proveedor tarda :p50 en hacerla llegar al celular del cliente (:p90 en el 90 %; :n mensajes).', $values),
                };
            }
            $serverSlow = ($spans['queue']['p90'] ?? 0) > 15;
            $providerSlow = ($spans['arrival']['p90'] ?? 0) > 30 || ($spans['delivery']['p90'] ?? 0) > 90;
            $checks[] = match (true) {
                $serverSlow => new DoctorCheck("whatsapp.speed.{$provider}", 'whatsapp', DoctorCheck::WARNING, __('Los chats con :name salen lento desde el servidor', ['name' => $name]),
                    __('Las respuestas esperan en las colas antes de salir. Revisa que Horizon esté corriendo y las colas al día (arriba), y si el servidor es pequeño, que no haya importaciones pesadas en curso.'), $items),
                $providerSlow => new DoctorCheck("whatsapp.speed.{$provider}", 'whatsapp', DoctorCheck::WARNING, __(':name tarda en avisar o en entregar los mensajes', ['name' => $name]),
                    $provider === 'imagina_whats'
                        ? __('El servidor va al día: la demora es de Imagina Whats. En su panel, en el número, revisa el ritmo humanizado (los segundos de espera entre mensajes), las horas silenciosas y el calentamiento, y que el celular del número tenga buena conexión.')
                        : __('El servidor va al día: la demora es del proveedor o del celular del cliente.'), $items),
                default => new DoctorCheck("whatsapp.speed.{$provider}", 'whatsapp', DoctorCheck::OK, __('Los chats con :name van al día (últimas 24 h)', ['name' => $name]), '', $items),
            };
        }

        return $checks;
    }

    private static function seconds(int $seconds): string
    {
        return $seconds < 90 ? $seconds.' s' : (int) round($seconds / 60).' min';
    }

    /** @return list<DoctorCheck> */
    private function whatsapp(): array
    {
        $checks = [];
        $metaAccounts = $this->count(fn () => ChannelAccount::withoutWorkspaceScope()->whereIn('provider', ['meta_cloud', 'meta_messenger', 'meta_instagram'])->where('status', '!=', 'disconnected')->count());
        $webhook = rtrim((string) config('app.url'), '/').'/webhooks/meta';
        $hasMetaApp = (string) config('igr-messaging.meta.app_id') !== '';
        if ((string) config('igr-messaging.meta.app_secret') === '' && ! $hasMetaApp && $metaAccounts === 0) {
            // Sin app de Meta y sin cuentas de Meta no hay webhooks que verificar: no es algo «por configurar».
            $checks[] = new DoctorCheck('whatsapp.app_secret', 'whatsapp', DoctorCheck::INFO, __('Sin el secreto de la app de Meta'),
                __('Solo hace falta para WhatsApp oficial, Messenger, Instagram o los leads de anuncios de Meta, y hoy no hay ninguno conectado. Cuando crees la app, copia su clave secreta (Configuración → Básica) a Plataforma → Ajustes → Meta.'), [], DoctorCheck::settings('meta'));
        } elseif ((string) config('igr-messaging.meta.app_secret') === '') {
            $checks[] = new DoctorCheck('whatsapp.app_secret', 'whatsapp', $metaAccounts > 0 ? DoctorCheck::ERROR : DoctorCheck::WARNING, __('Falta el secreto de la app de Meta'),
                __('Sin el secreto de la app de Meta los webhooks responden 403: no llegan los estados de los mensajes ni los mensajes entrantes de WhatsApp, Messenger e Instagram. Cópialo de la app de Meta (Configuración → Básica → Clave secreta) a Plataforma → Ajustes → Meta.'), [], DoctorCheck::settings('meta'));
        } else {
            $checks[] = new DoctorCheck('whatsapp.app_secret', 'whatsapp', DoctorCheck::OK, __('Secreto de la app de Meta configurado'));
        }
        $checks[] = (string) config('igr-messaging.meta.webhook_verify_token') === ''
            ? new DoctorCheck('whatsapp.verify_token', 'whatsapp', DoctorCheck::WARNING, __('Falta el token de verificación del webhook de Meta'),
                __('Genera el token en Plataforma → Ajustes → Meta y úsalo al registrar :url en la app de Meta.', ['url' => $webhook]), [], DoctorCheck::settings('meta'))
            : new DoctorCheck('whatsapp.verify_token', 'whatsapp', DoctorCheck::OK, __('Webhook de Meta: :url', ['url' => $webhook]));
        if (! $hasMetaApp) {
            $checks[] = new DoctorCheck('whatsapp.app_id', 'whatsapp', DoctorCheck::INFO, __('Sin app de Meta para conectar WhatsApp con un clic'),
                __('Mientras no esté la app de Meta (Plataforma → Ajustes → Meta), los clientes conectan su número a mano (identificador de la cuenta, del número y un token permanente).'), [], DoctorCheck::settings('meta'));
        }
        $checks = [...$checks, ...$this->chatSpeed()];
        $rates = WaRateCard::latestEffectiveFrom();
        $checks[] = $rates === null
            ? new DoctorCheck('whatsapp.rates', 'whatsapp', DoctorCheck::WARNING, __('Faltan las tarifas de WhatsApp'), __('Sin ellas las campañas no estiman su costo. Cárgalas en Plataforma → Ajustes → Tarifas de WhatsApp.'), [], DoctorCheck::settings('wa_rates'))
            : (WaRateCard::isStale()
                ? new DoctorCheck('whatsapp.rates', 'whatsapp', DoctorCheck::WARNING, __('Las tarifas de WhatsApp son del :date', ['date' => $rates->toDateString()]), __('Meta las cambia cada trimestre: revisa :url y actualízalas en Plataforma → Ajustes → Tarifas de WhatsApp.', ['url' => WaRateCard::SOURCE_URL]), [], DoctorCheck::settings('wa_rates'))
                : new DoctorCheck('whatsapp.rates', 'whatsapp', DoctorCheck::OK, __('Tarifas de WhatsApp vigentes desde el :date', ['date' => $rates->toDateString()])));

        return $checks;
    }

    /**
     * Cómo le fue a la IA en las últimas llamadas (lote 0.5.1, `AiHealth`): la última que falló, si no hubo una buena
     * después, con lo que contestó Anthropic; y si el gateway está llamando sin el modo estricto porque se rechazó.
     *
     * @return list<DoctorCheck>
     */
    private static function aiCalls(): array
    {
        $checks = [];
        $main = AiModels::resolve('sales_agent')['model'];
        $state = AiHealth::state($main);
        $failure = $state['failure'];
        $failedAt = $failure !== null ? CarbonImmutable::parse($failure['at']) : null;
        $okAt = $state['success'] !== null ? CarbonImmutable::parse($state['success']) : null;
        if ($failure !== null && $failedAt !== null && $failedAt->isAfter(now()->subDay()) && ($okAt === null || $okAt->isBefore($failedAt))) {
            $checks[] = new DoctorCheck('ai.calls', 'integrations', DoctorCheck::WARNING,
                __('La última llamada a la IA falló (:when)', ['when' => $failedAt->diffForHumans()]),
                AiProviderError::message($failure['code'], $failure['model']), [__('Detalle técnico: :detail', ['detail' => $failure['detail']])], DoctorCheck::settings('ai'));
        }
        if ($state['relaxed'] !== null) {
            $checks[] = new DoctorCheck('ai.relaxed', 'integrations', DoctorCheck::INFO, __('La IA funciona sin el modo estricto de las herramientas'),
                __('Anthropic rechazó las herramientas en modo estricto o el respaldo del servidor con :model, así que la plataforma llama sin eso por unas horas. Funciona igual; si se repite, revisa el detalle.', ['model' => $state['relaxed']['model']]),
                [__('Detalle técnico: :detail', ['detail' => $state['relaxed']['detail']])]);
        }

        return $checks;
    }

    /**
     * La búsqueda por significado de la biblioteca del agente (0.7.0): si está encendida, si el servicio de ML responde
     * y tiene el modelo cargado, y cuántos trozos esperan su vector. Sin ella el agente busca por palabras.
     */
    private static function semanticSearch(): DoctorCheck
    {
        $embedder = app(TextEmbedder::class);
        if (! (bool) config('igr-ai.knowledge.semantic', true)) {
            return new DoctorCheck('knowledge.semantic', 'integrations', DoctorCheck::INFO, __('La búsqueda por significado está apagada'),
                __('El agente busca en la biblioteca solo por palabras. Se enciende en Plataforma → Ajustes → IA.'), [], DoctorCheck::settings('ai'));
        }
        if (! $embedder->enabled()) {
            return new DoctorCheck('knowledge.semantic', 'integrations', DoctorCheck::INFO, __('La búsqueda por significado necesita el servicio de ML'),
                __('Falta el servicio de predicciones (IGR_ML_URL e IGR_ML_TOKEN en el servidor): el agente busca por palabras.'));
        }
        $waiting = KnowledgeChunk::withoutWorkspaceScope()->where(fn ($q) => $q->whereNull('embedding')->orWhere('embedding_model', '!=', $embedder->model())->orWhereNull('embedding_model'))->count();
        $items = $waiting > 0 ? [__(':n trozos de la biblioteca esperan su vector (se calculan cada 10 minutos).', ['n' => number_format($waiting, 0, ',', '.')])] : [];
        $status = $embedder->status();

        return match ($status['state']) {
            'ready' => new DoctorCheck('knowledge.semantic', 'integrations', DoctorCheck::OK, __('Búsqueda por significado lista'), '', $items),
            'loading' => new DoctorCheck('knowledge.semantic', 'integrations', DoctorCheck::INFO, __('La búsqueda por significado está preparando el modelo'),
                __('La primera vez el servicio de ML descarga el modelo (unos 240 MB) y lo carga; mientras tanto el agente busca por palabras.'), $items),
            'failed' => new DoctorCheck('knowledge.semantic', 'integrations', DoctorCheck::WARNING, __('No se pudo cargar el modelo de la búsqueda por significado'),
                __('Revisa que el servidor tenga salida a internet (huggingface.co) y espacio en disco en /opt/growth/shared; se vuelve a intentar solo cada 5 minutos. Mientras tanto el agente busca por palabras.'),
                array_values(array_filter([$status['error'] !== null ? __('Detalle técnico: :detail', ['detail' => $status['error']]) : null, ...$items]))),
            default => new DoctorCheck('knowledge.semantic', 'integrations', DoctorCheck::WARNING, __('El servicio de ML no responde'),
                __('La búsqueda por significado usa el servicio growth-ml de este servidor; mientras no responda, el agente busca por palabras.'), $items),
        };
    }

    /**
     * Notas de voz (0.16.0, inteligencia.md §6.13): qué servicio las pasa a texto y si responde. Sin transcripción el
     * agente le pide al cliente que escriba (o pasa el chat al equipo, según sus ajustes).
     */
    private static function transcription(): DoctorCheck
    {
        $provider = (string) config('igr-ai.media.transcription.provider', 'off');
        if ($provider === 'api') {
            return ApiTranscriber::configured()
                ? new DoctorCheck('media.transcription', 'integrations', DoctorCheck::OK, __('Notas de voz: se transcriben con un servicio externo'),
                    __('El audio sale hacia el servicio de transcripción que elegiste; nómbralo como encargado en tu aviso de privacidad.'), [], DoctorCheck::settings('ai'))
                : new DoctorCheck('media.transcription', 'integrations', DoctorCheck::WARNING, __('Faltan la URL o la clave del servicio de transcripción'),
                    __('Elegiste transcribir con un servicio externo, pero sin su URL y su clave las notas de voz quedan sin texto. Complétalas en Plataforma → Ajustes → IA o cambia a «En este servidor».'), [], DoctorCheck::settings('ai'));
        }
        if ($provider !== 'local') {
            return new DoctorCheck('media.transcription', 'integrations', DoctorCheck::INFO, __('Las notas de voz no se transcriben'),
                __('El agente no entiende los audios: le pide al cliente que escriba o pasa el chat a tu equipo. Se enciende en Plataforma → Ajustes → IA (en este servidor, sin costo, o con un servicio externo).'), [], DoctorCheck::settings('ai'));
        }
        $status = LocalTranscriber::status();
        $model = LocalTranscriber::model();

        return match ($status['state']) {
            'ready' => new DoctorCheck('media.transcription', 'integrations', DoctorCheck::OK, __('Notas de voz: se transcriben en este servidor (modelo :model)', ['model' => $model])),
            'loading' => new DoctorCheck('media.transcription', 'integrations', DoctorCheck::INFO, __('El modelo de voz se está preparando'),
                __('La primera vez el servicio de ML descarga el modelo :model (base, unos 150 MB; small, unos 480 MB) y lo carga; mientras tanto las notas esperan y se transcriben al terminar.', ['model' => $model]), [], DoctorCheck::settings('ai')),
            'failed' => new DoctorCheck('media.transcription', 'integrations', DoctorCheck::WARNING, __('No se pudo cargar el modelo de voz'),
                __('Revisa que el servidor tenga salida a internet (huggingface.co), espacio en disco en /opt/growth/shared y memoria libre (small pide cerca de 1 GB); se vuelve a intentar cada 5 minutos.'),
                $status['error'] !== null ? [__('Detalle técnico: :detail', ['detail' => $status['error']])] : [], DoctorCheck::settings('ai')),
            'off' => new DoctorCheck('media.transcription', 'integrations', DoctorCheck::WARNING, __('Las notas de voz necesitan el servicio de ML'),
                __('Elegiste transcribir en este servidor, pero falta el servicio de ML (IGR_ML_URL e IGR_ML_TOKEN; los crea el instalador). Mientras tanto las notas quedan sin texto.'), [], DoctorCheck::settings('ai')),
            default => new DoctorCheck('media.transcription', 'integrations', DoctorCheck::WARNING, __('El servicio de ML no responde'),
                __('Las notas de voz se transcriben en el servicio growth-ml de este servidor; mientras no responda, quedan sin texto y el agente pide que escriban.'),
                $status['error'] !== null ? [__('Detalle técnico: :detail', ['detail' => $status['error']])] : [], DoctorCheck::settings('ai')),
        };
    }

    /** Fotos y PDF (0.16.0): la IA los mira con Claude si está encendida. */
    private static function vision(): DoctorCheck
    {
        if (! (bool) config('igr-ai.media.vision', true)) {
            return new DoctorCheck('media.vision', 'integrations', DoctorCheck::INFO, __('La IA no mira las fotos ni los PDF'),
                __('El agente no sabe qué hay en una foto o un comprobante: pide que lo escriban o pasa el chat a tu equipo. Se enciende en Plataforma → Ajustes → IA.'), [], DoctorCheck::settings('ai'));
        }
        if (! AiAccess::anyway() || AiAccess::platformMissingKey()) {
            return new DoctorCheck('media.vision', 'integrations', DoctorCheck::INFO, __('Mirar fotos y PDF necesita la IA encendida'),
                __('Con la clave de Anthropic la IA describe las fotos y lee lo visible de los comprobantes de pago.'), [], DoctorCheck::settings('ai'));
        }

        return new DoctorCheck('media.vision', 'integrations', DoctorCheck::OK, __('La IA mira las fotos y los PDF que llegan al chat'));
    }

    /** @return list<DoctorCheck> */
    private function integrations(): array
    {
        $checks = [];
        if (! (bool) config('igr-ai.enabled')) {
            $checks[] = new DoctorCheck('ai.key', 'integrations', DoctorCheck::INFO, __('La IA está apagada'), __('Está apagada en Plataforma → Ajustes → IA: los informes y resúmenes usan plantillas sin IA.'), [], DoctorCheck::settings('ai'));
        } elseif (AiAccess::billing() === AiAccess::OWN) {
            // 0.70.0: la plataforma no paga IA; cada negocio la usa con su clave (no falta nada aquí).
            $checks[] = new DoctorCheck('ai.key', 'integrations', DoctorCheck::OK, __('Cada negocio usa la IA con su propia clave'));
        } else {
            $checks[] = (string) config('igr-ai.api_key') === ''
                ? new DoctorCheck('ai.key', 'integrations', DoctorCheck::WARNING, __('Falta la clave de Anthropic'), __('Sin la clave de Anthropic la IA queda apagada: el analista semanal, «Pregúntale a tus datos» y el agente de ventas no funcionan, y los informes usan plantillas. Pégala en Plataforma → Ajustes → IA.'), [], DoctorCheck::settings('ai'))
                : new DoctorCheck('ai.key', 'integrations', DoctorCheck::OK, __('Clave de Anthropic configurada'));
            if ((string) config('igr-ai.api_key') !== '') {
                array_push($checks, ...self::aiCalls());
            }
        }
        $checks[] = self::semanticSearch();
        $checks[] = self::transcription();
        $checks[] = self::vision();
        $checks[] = GoogleCalendar::configured()
            ? new DoctorCheck('integrations.google_calendar', 'integrations', DoctorCheck::OK, __('Google Calendar configurado para la agenda'))
            : new DoctorCheck('integrations.google_calendar', 'integrations', DoctorCheck::INFO, __('Google Calendar no está configurado'),
                __('La agenda funciona sin él, pero no revisa la disponibilidad del calendario de cada persona. Pon el cliente de Google en Plataforma → Ajustes → Google (el mismo sirve para Google Ads y Analytics).'), [], DoctorCheck::settings('google'));
        array_push($checks, ...self::payments());
        $broadcast = (string) config('broadcasting.default');
        if ($broadcast !== 'reverb') {
            $checks[] = new DoctorCheck('integrations.reverb', 'integrations', DoctorCheck::INFO, __('Tiempo real apagado'), __('Sin Reverb (BROADCAST_CONNECTION=reverb) la bandeja se actualiza cada 5 segundos en lugar de al instante.'));
        } else {
            $checks[] = (string) config('broadcasting.connections.reverb.key') === '' || (string) config('broadcasting.connections.reverb.secret') === ''
                ? new DoctorCheck('integrations.reverb', 'integrations', DoctorCheck::ERROR, __('Faltan las llaves de Reverb'), __('Con BROADCAST_CONNECTION=reverb hacen falta REVERB_APP_ID, REVERB_APP_KEY y REVERB_APP_SECRET.'))
                : new DoctorCheck('integrations.reverb', 'integrations', DoctorCheck::OK, __('Tiempo real con Reverb'));
        }
        $checks[] = (string) config('igr-predictions.ml.token') === ''
            ? new DoctorCheck('integrations.ml', 'integrations', DoctorCheck::INFO, __('El servicio de predicciones no tiene token'), __('Sin IGR_ML_TOKEN (lo crea el instalador) las predicciones de valor futuro y próxima compra usan solo la heurística. Vuelve a correr el instalador en el servidor para que lo cree.'))
            : new DoctorCheck('integrations.ml', 'integrations', DoctorCheck::OK, __('Servicio de predicciones configurado'));

        return $checks;
    }

    /** @return list<DoctorCheck> los cobros en línea de los planes (0.74.0) */
    private static function payments(): array
    {
        $configured = app(BillingGateways::class)->configured();
        $link = DoctorCheck::settings('payments');
        if ($configured === []) {
            return [new DoctorCheck('payments.gateways', 'integrations', DoctorCheck::INFO, __('Los planes no se pagan en línea'),
                __('Conecta Mercado Pago o PayPal en Plataforma → Ajustes → Cobros en línea para que tus clientes activen el cobro automático y paguen sus facturas.'), [], $link)];
        }
        $checks = [];
        foreach ($configured as $gateway) {
            $label = BillingGateways::label($gateway->name());
            $checks[] = match (true) {
                RejectedKeys::is($gateway->name()) => new DoctorCheck('payments.'.$gateway->name(), 'integrations', DoctorCheck::ERROR, __(':provider no acepta las llaves guardadas', ['provider' => $label]),
                    __('Nadie puede pagar con :provider ni se confirman los pagos. Guarda las llaves vigentes y prueba la conexión.', ['provider' => $label]), [], $link),
                $gateway->test() => new DoctorCheck('payments.'.$gateway->name(), 'integrations', DoctorCheck::WARNING, __(':provider está en modo de pruebas', ['provider' => $label]),
                    __('Los cobros de los planes no son de verdad. Pon las llaves de producción para cobrar.'), [], $link),
                $gateway->name() === BillingGateway::PAYPAL && (string) config('igr-plans.gateways.paypal.webhook_id') === '' => new DoctorCheck('payments.paypal', 'integrations', DoctorCheck::WARNING,
                    __('Faltan los avisos de PayPal'), __('Sin ellos los pagos se confirman hasta una hora después. Usa «Activar los avisos» en Plataforma → Ajustes → Cobros en línea.'), [], $link),
                default => new DoctorCheck('payments.'.$gateway->name(), 'integrations', DoctorCheck::OK, __(':provider listo para cobrar los planes', ['provider' => $label])),
            };
        }
        try {
            $names = fn ($query): array => $query->join('accounts', 'accounts.id', '=', 'billing_subscriptions.account_id')->orderBy('accounts.name')->limit(20)->pluck('accounts.name')->map(fn ($n) => (string) $n)->all();
            $stopping = $names(DB::table('billing_subscriptions')->where('billing_subscriptions.status', BillingSubscription::CANCELLED)->whereNull('provider_ended_at')->where('cancelled_at', '<=', now()->subHours(3)));
            $stale = $names(DB::table('billing_subscriptions')->whereIn('billing_subscriptions.status', BillingSubscription::LIVE)
                ->where(fn ($q) => $q->where('last_synced_at', '<=', now()->subDays(2))->orWhere(fn ($w) => $w->whereNull('last_synced_at')->where('activated_at', '<=', now()->subDays(2)))));
            $missing = $names(DB::table('billing_subscriptions')->where('billing_subscriptions.status', BillingSubscription::ACTIVE)->whereNotNull('missing_since'));
            $review = DB::table('billing_payments')->whereNotNull('review')->whereNull('reviewed_at')->count();
        } catch (Throwable) {
            return $checks;
        }
        if ($stopping !== []) {
            $checks[] = new DoctorCheck('payments.stopping', 'integrations', DoctorCheck::ERROR, __('Hay cobros automáticos cancelados que la pasarela no ha confirmado'),
                __('Se vuelve a pedir cada hora. Si sigue así, cancélalos en Mercado Pago o PayPal para que no se cobre otra vez.'), array_values($stopping), 'pestana=cobros');
        }
        if ($stale !== []) {
            $checks[] = new DoctorCheck('payments.stale', 'integrations', DoctorCheck::ERROR, __('Hay cobros automáticos que no se pueden consultar'),
                __('La pasarela no responde por ellos hace más de dos días: puede que se crearan con otras llaves. Revisa Plataforma → Ajustes → Cobros en línea.'), array_values($stale), $link);
        }
        if ($missing !== []) {
            $checks[] = new DoctorCheck('payments.missing', 'integrations', DoctorCheck::ERROR, __('Hay cobros automáticos que no llegaron'),
                __('Están activos, pero la pasarela no cobró en la fecha ni dijo que falló. Míralos en la pasarela y pide que cambien el medio de pago si la tarjeta ya no sirve.'), array_values($missing), 'pestana=cobros');
        }
        if ($review > 0) {
            $checks[] = new DoctorCheck('payments.review', 'integrations', DoctorCheck::WARNING, trans_choice(':n pago por revisar|:n pagos por revisar', $review, ['n' => $review]),
                __('Un pago repetido, uno que no cuadra o una devolución. Míralos en Plataforma → Cobros.'), [], 'pestana=cobros');
        }

        return $checks;
    }

    /** @return list<DoctorCheck> */
    private function data(): array
    {
        $checks = [];
        $admins = $this->count(fn () => User::query()->where('is_platform_admin', true)->count());
        $without2fa = $this->count(fn () => User::query()->where('is_platform_admin', true)->whereNull('two_factor_confirmed_at')->count());
        $checks[] = $admins === 0
            ? new DoctorCheck('data.admins', 'data', DoctorCheck::ERROR, __('Nadie administra la plataforma'), __('Nadie puede abrir Plataforma: crea a la primera persona en el servidor con «growth-php artisan igr:admin:create correo». Las demás se agregan en Plataforma → Ajustes → Administradores.'))
            : ($without2fa > 0
                ? new DoctorCheck('data.admins', 'data', DoctorCheck::WARNING, trans_choice(':n administrador sin verificación en dos pasos|:n administradores sin verificación en dos pasos', $without2fa, ['n' => $without2fa]), __('Sin ella no entran a Plataforma ni a Horizon. Se activa en Seguridad.'))
                : new DoctorCheck('data.admins', 'data', DoctorCheck::OK, trans_choice(':n persona administra la plataforma|:n personas administran la plataforma', $admins, ['n' => $admins])));

        $default = PlanCatalog::defaultPlanId();
        $unassigned = $this->count(fn () => self::withoutPlan()->count());
        if ($default === null) {
            $checks[] = new DoctorCheck('data.default_plan', 'data', app()->environment('production') ? DoctorCheck::ERROR : DoctorCheck::INFO, __('Sin plan, todo está permitido'),
                __('Con «none» cualquier cuenta sin plan recibe todos los módulos, la IA y el correo por la plataforma. Úsalo solo en desarrollo; en producción elige el plan por defecto en Plataforma → Ajustes → Registro y seguridad.'), [], DoctorCheck::settings('security'));
        } elseif ($unassigned > 0) {
            $checks[] = new DoctorCheck('data.default_plan', 'data', DoctorCheck::INFO, trans_choice(':n cuenta no tiene plan|:n cuentas no tienen plan', $unassigned, ['n' => $unassigned]),
                __('Entran a ver sus datos, pero no atienden chats. Asígnales su plan en Plataforma → Clientes.'), $this->unassignedAccounts());
        }

        $checks[] = $this->sites();
        $checks[] = $this->signatures();
        $checks[] = $this->exchangeRates();

        return $checks;
    }

    /**
     * S14: los sitios con un plugin anterior a la 0.1.4 firman con v1 (sin método, ruta ni nonce). Dice cuándo se puede
     * apagar la v1 y avisa si ya se apagó y algún sitio todavía la usa (sus datos dejan de llegar).
     */
    private function signatures(): DoctorCheck
    {
        $legacy = $this->legacySignatureSites();
        $min = RequestSignature::V2_MIN_PLUGIN_VERSION;
        $link = DoctorCheck::settings('security');
        if (SiteSignatures::acceptsV1()) {
            return $legacy === []
                ? new DoctorCheck('data.signature', 'data', DoctorCheck::INFO, __('Todos los sitios firman con la versión 2'),
                    __('Ya puedes dejar de aceptar la firma anterior: apaga «Aceptar la firma anterior del plugin» en Plataforma → Ajustes → Registro y seguridad.'), [], $link)
                : new DoctorCheck('data.signature', 'data', DoctorCheck::INFO,
                    trans_choice(':n sitio todavía firma con la versión 1|:n sitios todavía firman con la versión 1', count($legacy), ['n' => count($legacy)]),
                    __('Se sigue aceptando mientras tengan un plugin anterior a la :v. Cuando todos lo actualicen, apaga «Aceptar la firma anterior del plugin» en Plataforma → Ajustes → Registro y seguridad.', ['v' => $min]),
                    array_slice($legacy, 0, 50), $link);
        }

        return $legacy === []
            ? new DoctorCheck('data.signature', 'data', DoctorCheck::OK, __('Solo se acepta la firma versión 2'))
            : new DoctorCheck('data.signature', 'data', DoctorCheck::ERROR,
                trans_choice(':n sitio firma con la versión 1 y el hub ya no la acepta|:n sitios firman con la versión 1 y el hub ya no la acepta', count($legacy), ['n' => count($legacy)]),
                __('Sus datos no llegan. Que instalen el plugin :v o más nuevo, o vuelve a encender «Aceptar la firma anterior del plugin» en Plataforma → Ajustes → Registro y seguridad mientras tanto.', ['v' => $min]),
                array_slice($legacy, 0, 50), $link);
    }

    /**
     * Los sitios conectados que todavía firman con la v1 (plugin anterior a la 0.1.4), como «host (versión)».
     *
     * @return list<string>
     */
    public function legacySignatureSites(): array
    {
        $legacy = [];
        try {
            $sites = Site::withoutWorkspaceScope()->whereCan(SiteCapabilities::COMMANDS)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('host')->limit(500)->get(['id', 'host', 'install', 'plugin_version']);
        } catch (Throwable) {
            $sites = collect();
        }
        foreach ($sites as $site) {
            if (! SiteSignatures::speaksV2($site)) {
                $version = $site->getAttribute('plugin_version');
                $legacy[] = $site->host.' ('.(is_string($version) && $version !== '' ? $version : __('versión desconocida')).')';
            }
        }

        return $legacy;
    }

    /** F5: el configuration set y su destino de eventos (lo deja `igr:ses:setup` o el alta y la prueba de un canal SES). */
    private function sesEvents(): DoctorCheck
    {
        $last = SesEventSetup::lastResult();
        $set = SesEventSetup::configurationSet();
        if ($last === null) {
            return new DoctorCheck('email.ses_events', 'email', DoctorCheck::WARNING, __('El configuration set :set no se ha revisado', ['set' => $set]),
                __('Se prepara solo cada noche (03:47) y al conectar o probar un canal SES; para no esperar, usa «Preparar ahora» en Plataforma → Ajustes → Amazon SES.'), [], DoctorCheck::settings('ses'));
        }
        $when = is_string($last['checked_at'] ?? null) ? (string) $last['checked_at'] : '';

        return match ($last['status'] ?? 'error') {
            'ok' => new DoctorCheck('email.ses_events', 'email', DoctorCheck::OK, __('Configuration set :set con eventos hacia SNS', ['set' => $set])),
            'no_topic' => new DoctorCheck('email.ses_events', 'email', DoctorCheck::WARNING, __('El configuration set :set no tiene destino de eventos', ['set' => $set]), (string) ($last['message'] ?? ''), [], DoctorCheck::settings('ses')),
            default => new DoctorCheck('email.ses_events', 'email', DoctorCheck::ERROR, __('No se pudo preparar el configuration set :set', ['set' => $set]),
                trim((string) ($last['message'] ?? '').' '.__('Última revisión: :at. Corrige y usa «Preparar ahora» en Plataforma → Ajustes → Amazon SES.', ['at' => $when])), [], DoctorCheck::settings('ses')),
        };
    }

    /**
     * El correo que entra (0.96.0, docs/diseno/correo-que-entra.md §6). Quien no lo quiere solo lo ve como información. Es un error cuando ya
     * había negocios recibiendo y dejó de servir (desapareció el registro MX, la regla o el permiso, o el Worker firma con otro secreto).
     */
    private function inboundMail(): DoctorCheck
    {
        /** @param list<string> $items */
        $check = fn (string $status, string $title, string $detail = '', array $items = []): DoctorCheck => new DoctorCheck('email.inbound', 'email', $status, $title, $detail, array_values(array_map(strval(...), $items)),
            $status === DoctorCheck::OK ? null : DoctorCheck::settings('inbound'));
        $domain = Mailboxes::domain();
        if ($domain === null) {
            return $check(DoctorCheck::INFO, __('Los negocios todavía no pueden recibir correos en Conversaciones'),
                __('Si quieres ofrecerlo, prepara un subdominio para recibir en Plataforma → Ajustes → Correo que entra. Mientras tanto a ellos no se les muestra.'));
        }
        $using = $this->count(fn () => Mailboxes::inUse());
        $door = Reception::via() === Reception::DOOR;
        $last = $door ? null : ReceivingSetup::lastResult();
        $items = [];
        foreach ((array) ($last['steps'] ?? []) as $step) {
            if (! in_array($step['status'], ['ok', 'done', 'waiting'], true)) {
                $items[] = (string) $step['detail'];
            }
        }
        $state = MailDoor::state();
        $broken = Reception::failing();
        if (Reception::ready() && ! $broken) {
            return MailSilence::forEveryone() !== null && $using > 0 ? $check(DoctorCheck::ERROR, __('A los negocios no les están entrando correos (:domain)', ['domain' => $domain]), PlatformAlerts::silence())
                : $check(DoctorCheck::OK, __('Los negocios pueden recibir correos (:domain)', ['domain' => $domain]));
        }
        if ($door) {
            $detail = match (true) {
                ! MailDoor::configured() => __('Crea la dirección y el secreto en Plataforma → Ajustes → Correo que entra y ponlos en el servicio que recibe los correos.'),
                $state['refused'] !== null => $state['refused']['reason'] === 'time'
                    ? __('El servicio que entrega los correos los manda con la hora mal, y no se aceptan. Revisa cómo la calcula.')
                    : __('El servicio que entrega los correos firma con otro secreto, y no se aceptan. Pon el de Plataforma → Ajustes → Correo que entra, o crea uno nuevo.'),
                default => __('Todavía no llega el primero. Manda un correo de prueba a cualquier dirección de :domain.', ['domain' => $domain]),
            };
        } else {
            $detail = $last === null ? __('Usa «Preparar ahora» en Plataforma → Ajustes → Correo que entra.')
                : __('Corrige lo que falta y usa «Preparar ahora» en Plataforma → Ajustes → Correo que entra. Última revisión: :at.', ['at' => (string) ($last['checked_at'] ?? '')]);
        }

        return Reception::ready() && $broken && $using > 0
            ? $check(DoctorCheck::ERROR, trans_choice('La plataforma dejó de recibir correos: hay :n dirección de los negocios esperando|La plataforma dejó de recibir correos: hay :n direcciones de los negocios esperando', $using, ['n' => $using]), $detail, $items)
            : $check(DoctorCheck::WARNING, __('Falta terminar de preparar el correo que entra (:domain)', ['domain' => $domain]), $detail, $items);
    }

    /** F11: tasas de cambio para mostrar el costo de los mensajes en la moneda de cada espacio de trabajo. */
    private function exchangeRates(): DoctorCheck
    {
        try {
            $rates = app(ExchangeRates::class);
            $missing = [];
            $stale = [];
            foreach (ExchangeRates::currencies() as $currency) {
                $d = $rates->describe($currency);
                if ($d['rate'] === null) {
                    $missing[] = $currency;
                } elseif ($d['stale']) {
                    $stale[] = $currency.' ('.$d['date'].')';
                }
            }
        } catch (Throwable) {
            return new DoctorCheck('data.fx', 'data', DoctorCheck::WARNING, __('No se pudieron revisar las tasas de cambio'), __('Revisa la base de datos y usa «Actualizar ahora» en Plataforma → Tasas de cambio.'), [], 'pestana=fx');
        }
        $status = UpdateExchangeRates::status();
        $error = is_array($status) && ($status['ok'] ?? true) === false ? ' '.__('Último error: :error', ['error' => (string) ($status['error'] ?? '')]) : '';
        if ($missing !== []) {
            return new DoctorCheck('data.fx', 'data', DoctorCheck::WARNING, __('Faltan tasas de cambio'),
                __('Sin ellas el costo de los mensajes se muestra en dólares. Usa «Actualizar ahora» o fija la tasa a mano en Plataforma → Tasas de cambio.').$error, $missing, 'pestana=fx');
        }
        if ($stale !== []) {
            return new DoctorCheck('data.fx', 'data', DoctorCheck::WARNING, __('Tasas de cambio desactualizadas'),
                __('Rige la última tasa conocida. Revisa que las tareas programadas corran y que el servidor llegue a la fuente (Plataforma → Ajustes → Tasas de cambio), o fija la tasa a mano en Plataforma → Tasas de cambio.').$error, $stale, 'pestana=fx');
        }

        return new DoctorCheck('data.fx', 'data', DoctorCheck::OK, __('Tasas de cambio al día'));
    }

    private function sites(): DoctorCheck
    {
        $bundled = PluginRelease::bundledVersion();
        $min = (string) config('igr.min_plugin_version', '0.1.0');
        $outdated = [];
        $tooOld = 0;
        try {
            $sites = Site::withoutWorkspaceScope()->whereCan(SiteCapabilities::COMMANDS)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('host')->limit(500)->get(['id', 'host', 'install', 'plugin_version']);
        } catch (Throwable) {
            $sites = collect();
        }
        foreach ($sites as $site) {
            $version = $site->getAttribute('plugin_version');
            $version = is_string($version) ? $version : null;
            if (PluginRelease::behind($site, $min)) {
                $tooOld++;
            }
            if (PluginRelease::behind($site, $bundled ?? $min)) {
                $outdated[] = $site->host.' ('.($version ?? __('versión desconocida')).')';
            }
        }
        if ($outdated === []) {
            return new DoctorCheck('data.plugin', 'data', DoctorCheck::OK, $bundled !== null
                ? __('Todos los sitios tienen el plugin al día (:v)', ['v' => $bundled])
                : __('Todos los sitios tienen el plugin al día'));
        }

        return new DoctorCheck('data.plugin', 'data', $tooOld > 0 ? DoctorCheck::ERROR : DoctorCheck::WARNING,
            trans_choice(':n sitio tiene el plugin viejo|:n sitios tienen el plugin viejo', count($outdated), ['n' => count($outdated)]),
            __('La versión actual es :v. Descárgala desde Sitios → Descargar el plugin e instálala en WordPress (Plugins → Añadir nuevo → Subir plugin).', ['v' => $bundled ?? $min]),
            array_slice($outdated, 0, 50));
    }

    /** Las cuentas que no pagan un plan: sin ninguno o con el que rige por defecto, al que vuelve quien deja el suyo (0.98.0). */
    private static function withoutPlan(): Builder
    {
        return DB::table('accounts')->where(fn ($q) => $q->whereNull('plan_id')->orWhereIn('plan_id', ['', (string) PlanCatalog::noPlanId()]));
    }

    /** @return list<string> */
    private function unassignedAccounts(): array
    {
        try {
            return array_values(array_map(fn ($n) => (string) $n, self::withoutPlan()->orderBy('name')->limit(50)->pluck('name')->all()));
        } catch (Throwable) {
            return [];
        }
    }

    private function failedJobs(): ?int
    {
        try {
            return (int) DB::table((string) config('queue.failed.table', 'failed_jobs'))->where('failed_at', '>=', now()->subDay())->count();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param callable(): int $query */
    private function count(callable $query): int
    {
        try {
            return (int) $query();
        } catch (Throwable) {
            return 0;
        }
    }
}
