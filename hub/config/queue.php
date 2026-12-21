<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        // retry_after debe superar el timeout del job más largo de estas colas (300 s: reporte mensual, lotes de
        // campaña, avisos de producto). Con 90 s, el worker los tomaba otra vez mientras seguían corriendo y se
        // enviaban dos veces. Lo vigila tests/Unit/Config/QueueTimeoutsTest.php.
        //
        // `redis-fair` (0.72.0): la cola de Redis de Horizon con reparto justo entre negocios (config/igr-queues.php,
        // `App\Support\Queue\FairRedisQueue`). Las tres conexiones comparten las mismas colas de Redis.
        'redis' => [
            'driver' => 'redis-fair',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 330),
            'block_for' => null,
            'after_commit' => false,
            // Los aplazados a los que les llegó la hora entran de a tandas: miles a las 8:00 no detienen a Redis.
            'migration_batch_size' => 500,
        ],

        // Las mismas colas, para los procesos que atienden lo que alguien espera en el chat: el proceso queda dormido en
        // Redis (BLPOP) y despierta apenas entra un trabajo, en vez de preguntar cada 3 segundos (0.72.0).
        'redis-live' => [
            'driver' => 'redis-fair',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'ai:live',
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 330),
            'block_for' => 1,
            'after_commit' => false,
            'migration_batch_size' => 500,
        ],

        // Misma cola de Redis, pero para los jobs largos de `analytics` (importaciones,
        // segmentos completos, RFM y hallazgos): retry_after debe superar su timeout
        // (30 min) o el worker los tomaría de nuevo mientras siguen corriendo.
        'redis-long' => [
            'driver' => 'redis-fair',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'analytics',
            'retry_after' => (int) env('REDIS_LONG_QUEUE_RETRY_AFTER', 1900),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
