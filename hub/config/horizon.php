<?php

use App\Http\Middleware\TrackUserSession;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

$smallProfile = env('IGR_WORKERS_PROFILE') === 'small';
// Procesos de la IA (0.72.0): los escribe `growth-system` según la RAM (los mismos valores en config/igr-queues.php).
$aiLive = max(1, (int) env('IGR_AI_LIVE_PROCESSES', 2));
$ai = max(1, (int) env('IGR_AI_PROCESSES', 2));

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    // 0.67.0 (A2): una sesión cerrada desde «Seguridad» o por un cambio de contraseña tampoco entra a Horizon.
    'middleware' => ['web', TrackUserSession::class, AuthenticateSession::class],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    // Lo enciende la unidad de systemd growth-horizon.service, junto con KillMode=process (`HorizonFastStop`, 0.84.0): sin ella, al
    // salir Horizon systemd cortaría los trabajos en curso.
    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    /*
    | Perfil de procesos (docs/despliegue.md §7): `IGR_WORKERS_PROFILE=small` lo escribe install.sh en
    | servidores con poca RAM. Junta las colas en tres supervisores (5 procesos de trabajo en vez de ~30):
    | uno atiende todas las colas cortas en orden de prioridad, otro la IA que contesta en el chat (0.72.0) y otro
    | los trabajos largos de `analytics`. Los trabajos que necesitan otro número de intentos lo declaran en su
    | clase ($tries).
    |
    | La IA del chat va aparte (`ai:live`, 0.72.0): un cliente que espera respuesta no hace fila detrás de resúmenes,
    | calificaciones ni pruebas. Procesos fijos (`simple`) porque cada respuesta tarda segundos esperando al modelo, y
    | por la conexión `redis-live`, que despierta al proceso apenas llega algo en vez de preguntar cada 3 segundos.
    */
    'defaults' => $smallProfile ? [
        'supervisor-small' => [
            'connection' => 'redis-live', // las mismas colas que `redis`, sin la espera de 3 s entre preguntas
            // `messages:live` primero (0.10.3): lo que se escribe en el chat no espera detrás de nada.
            'queue' => [
                'messages:live', 'projections', 'triggers', 'flows',
                'messages:whatsapp', 'messages:email', 'messages:sms', 'messages:messenger', 'messages:instagram', 'messages:web', 'messages:push',
                // Las campañas, detrás de todo lo que sale a una persona (0.75.0): 5.000 correos no retrasan un aviso.
                'messages:campaign',
                'conversions:meta', 'conversions:google', 'conversions:tiktok', 'conversions:linkedin', 'ai', 'default',
            ],
            'balance' => false,
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 85, // menor que el retry_after de la conexión redis
            'sleep' => 0,
            'nice' => 0,
        ],
        'supervisor-small-live' => [
            'connection' => 'redis-live',
            // Si la IA está libre, ayuda con los mensajes del chat (la otra supervisión puede estar ocupada).
            'queue' => ['ai:live', 'messages:live'],
            'balance' => false,
            'minProcesses' => $aiLive,
            'maxProcesses' => $aiLive,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 180,
            'sleep' => 0,
        ],
        'supervisor-small-analytics' => [
            'connection' => 'redis-long', // retry_after de 1900 s (config/queue.php)
            'queue' => ['analytics'],
            'balance' => false,
            'maxProcesses' => 1,
            'memory' => 256,
            'tries' => 2,
            'timeout' => 1800,
        ],
    ] : [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['projections', 'default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        // Flujos y segmentos en tiempo real (hub/CLAUDE.md §15: triggers, 4 workers en producción).
        'supervisor-triggers' => [
            'connection' => 'redis',
            'queue' => ['triggers'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'tries' => 3,
            'timeout' => 60,
        ],
        // Jobs pesados nocturnos: segmentos completos, RFM, KPI, hallazgos (analytics, 2 workers).
        'supervisor-analytics' => [
            'connection' => 'redis-long', // retry_after de 1900 s (config/queue.php)
            'queue' => ['analytics'],
            'balance' => 'simple',
            'maxProcesses' => 2,
            'tries' => 2,
            'timeout' => 1800,
        ],
        // Flujos: AdvanceFlowRun (hub/CLAUDE.md §15: flows, 4 workers en producción).
        'supervisor-flows' => [
            'connection' => 'redis',
            'queue' => ['flows'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'tries' => 3,
            'timeout' => 60,
        ],
        // Las respuestas de la bandeja y del agente con IA (`messages:live`, 0.10.3): con sus propios procesos y sin esperar
        // la siguiente pregunta a Redis (0.72.0).
        'supervisor-messages-live' => [
            'connection' => 'redis-live',
            'queue' => ['messages:live'],
            'balance' => 'simple',
            'maxProcesses' => 2,
            'tries' => 5,
            'timeout' => 60,
            'sleep' => 0,
        ],
        // Envíos por canal con límite por cuenta (messages:*, 2 a 4 workers por canal). Las campañas, en su propia cola
        // (0.75.0): lo automático de cada canal no espera detrás de ellas.
        'supervisor-messages' => [
            'connection' => 'redis',
            'queue' => ['messages:whatsapp', 'messages:email', 'messages:sms', 'messages:messenger', 'messages:instagram', 'messages:web', 'messages:push', 'messages:campaign'],
            'balance' => 'auto',
            'maxProcesses' => 3,
            'tries' => 5,
            'timeout' => 60,
        ],
        // Conversiones hacia anuncios (hub/CLAUDE.md §15: conversions:*, 2 workers).
        'supervisor-conversions' => [
            'connection' => 'redis',
            'queue' => ['conversions:meta', 'conversions:google', 'conversions:tiktok', 'conversions:linkedin'],
            'balance' => 'simple',
            'maxProcesses' => 2,
            'tries' => 1,
            'timeout' => 30,
        ],
        // La IA que contesta en el chat (0.72.0): el agente, las notas de voz y fotos, la intención de cada entrante y los
        // comentarios. Con más memoria en el servidor, `growth-system` sube IGR_AI_LIVE_PROCESSES.
        'supervisor-ai-live' => [
            'connection' => 'redis-live',
            'queue' => ['ai:live'],
            'balance' => 'simple',
            'maxProcesses' => $aiLive,
            'tries' => 3,
            'timeout' => 180,
            'sleep' => 0,
        ],
        // El resto de llamadas a modelos: resúmenes, calificaciones, pruebas del agente, sugerencias y analista.
        'supervisor-ai' => [
            'connection' => 'redis',
            'queue' => ['ai'],
            'balance' => 'simple',
            'maxProcesses' => $ai,
            'tries' => 3,
            'timeout' => 120,
        ],
    ],

    'environments' => $smallProfile ? ['production' => [], 'local' => []] : [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'supervisor-triggers' => [
                'maxProcesses' => 4,
            ],
            'supervisor-flows' => [
                'maxProcesses' => 4,
            ],
            // Una por cola como mínimo (son 8) y margen para la que más tenga.
            'supervisor-messages' => [
                'maxProcesses' => 11,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
