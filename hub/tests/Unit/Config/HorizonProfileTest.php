<?php

declare(strict_types=1);

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Jobs\SendMessageJob;

/*
 * Perfil de procesos de Horizon (docs/despliegue.md §7): en servidores con poca RAM, install.sh escribe
 * IGR_WORKERS_PROFILE=small y Horizon junta las colas en tres supervisores.
 */

/**
 * @param  array<string, string>  $env  otras variables del .env (procesos de la IA)
 * @return array<string, mixed>
 */
function horizonConfigWithProfile(?string $profile, array $env = [], string $file = 'horizon'): array
{
    $env = array_filter(['IGR_WORKERS_PROFILE' => $profile] + $env, fn ($v) => $v !== null);
    $keys = ['IGR_WORKERS_PROFILE', 'IGR_AI_LIVE_PROCESSES', 'IGR_AI_PROCESSES'];
    $clear = function () use ($keys): void {
        foreach ($keys as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    };
    $clear();
    foreach ($env as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
    try {
        return require base_path("config/{$file}.php");
    } finally {
        $clear();
    }
}

/**
 * @param  array<string, mixed>  $config
 * @return array<string, list<int>> cola → cada cuánto se da por perdido un trabajo (`retry_after`) en quien la atiende
 */
function horizonQueues(array $config): array
{
    $queues = [];
    foreach ($config['defaults'] as $supervisor) {
        foreach ($supervisor['queue'] as $queue) {
            $queues[$queue][] = (int) config("queue.connections.{$supervisor['connection']}.retry_after");
        }
    }
    ksort($queues);

    return array_map(fn (array $v): array => array_values(array_unique($v)), $queues);
}

it('el perfil pequeño atiende las mismas colas, con la misma paciencia, que el estándar', function () {
    $standard = horizonConfigWithProfile(null);
    $small = horizonConfigWithProfile('small');

    expect(horizonQueues($small))->toBe(horizonQueues($standard));
});

it('el perfil pequeño usa 5 procesos de trabajo y no lo agranda ningún entorno', function () {
    $small = horizonConfigWithProfile('small');

    // Dos para lo corto, dos para la IA del chat (uno con menos de 2 GB) y uno para lo largo.
    expect(array_sum(array_column($small['defaults'], 'maxProcesses')))->toBe(5)
        ->and(array_sum(array_column(horizonConfigWithProfile('small', ['IGR_AI_LIVE_PROCESSES' => '1'])['defaults'], 'maxProcesses')))->toBe(4)
        ->and($small['environments'])->toBe(['production' => [], 'local' => []]);
});

it('la IA del chat tiene sus propios procesos, los que diga el servidor', function (?string $profile, string $supervisor) {
    $config = horizonConfigWithProfile($profile, ['IGR_AI_LIVE_PROCESSES' => '12', 'IGR_AI_PROCESSES' => '4']);
    $live = $config['defaults'][$supervisor];

    expect($live['queue'][0])->toBe('ai:live')
        ->and($live['queue'])->not->toContain('ai')
        ->and($live['maxProcesses'])->toBe(12)
        ->and($config['environments']['production'][$supervisor] ?? null)->toBeNull();
    foreach ($config['defaults'] as $name => $other) {
        if ($name !== $supervisor) {
            expect($other['queue'])->not->toContain('ai:live');
        }
    }

    // Un solo negocio nunca ocupa todos los procesos.
    $queues = horizonConfigWithProfile($profile, ['IGR_AI_LIVE_PROCESSES' => '12', 'IGR_AI_PROCESSES' => '4'], 'igr-queues');
    expect($queues['fair']['windows'])->toBe(['ai:live' => 8, 'ai' => 2, 'analytics' => 1]);
})->with([[null, 'supervisor-ai-live'], ['small', 'supervisor-small-live']]);

it('el timeout de cada supervisor es menor que el retry_after de su conexión', function () {
    foreach ([horizonConfigWithProfile('small'), horizonConfigWithProfile(null)] as $config) {
        foreach ($config['defaults'] as $name => $supervisor) {
            expect($supervisor['timeout'])->toBeLessThan((int) config("queue.connections.{$supervisor['connection']}.retry_after"), $name);
        }
    }
});

it('sin la variable queda el perfil estándar', function () {
    $standard = horizonConfigWithProfile(null);

    expect($standard['defaults'])->toHaveKey('supervisor-messages')
        ->and($standard['environments']['production']['supervisor-messages']['maxProcesses'])->toBe(11);
});

it('la cola de cada canal, de lo que se escribe en el chat y de las campañas la atiende algún proceso (0.75.0)', function (?string $profile) {
    $attended = array_keys(horizonQueues(horizonConfigWithProfile($profile)));
    foreach (Channel::cases() as $channel) {
        if ($channel === Channel::LinkedIn) {
            continue; // solo trae comentarios a la bandeja: no manda mensajes (LinkedInPageDriver)
        }
        foreach (['flow', 'inbox', 'campaign', null] as $source) {
            // Los avisos del navegador nunca salieron desde la 0.57.0 porque nadie atendía `messages:push`.
            expect($attended)->toContain(SendMessageJob::queueFor($channel->value, $source));
        }
    }
})->with([null, 'small']);

it('en el perfil pequeño una campaña no va delante de ningún mensaje automático (0.75.0)', function () {
    $queues = horizonConfigWithProfile('small')['defaults']['supervisor-small']['queue'];
    $campaign = array_search('messages:campaign', $queues, true);
    foreach (array_filter(Channel::cases(), fn (Channel $c) => $c !== Channel::LinkedIn) as $channel) {
        expect(array_search(SendMessageJob::queueFor($channel->value, 'flow'), $queues, true))->toBeLessThan($campaign);
    }
});
