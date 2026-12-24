<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Login\AppTokens;
use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;

/**
 * Hablar con una app conectada (0.90.0): con su permiso al día y dentro de un solo plazo. Si la app rechaza un permiso de una entrada con cuenta,
 * se renueva y se repite **una** vez: quien no deja entrar no hizo nada de lo que se le pidió.
 */
final class AppConnection
{
    /**
     * @template T
     *
     * @param  callable(AppClient): T  $use
     * @return T
     *
     * @throws AppError
     */
    public static function use(AgentApp $app, Deadline $deadline, callable $use): mixed
    {
        $access = AppTokens::access($app, $deadline);
        try {
            return self::once($app, $access, $deadline, $use);
        } catch (AppError $e) {
            if ($e->reason !== 'auth' || $app->auth !== 'login') {
                throw $e;
            }

            return self::once($app, AppTokens::access($app, $deadline, refused: $app->secret('access_token')), $deadline, $use);
        }
    }

    /**
     * @template T
     *
     * @param  callable(AppClient): T  $use
     * @return T
     */
    private static function once(AgentApp $app, AppAccess $access, Deadline $deadline, callable $use): mixed
    {
        $client = new AppClient($access, $app->protocol, $deadline);
        try {
            $answer = $use($client);
            // Con qué versión habla: la próxima vez no hay que averiguarlo.
            if ($client->protocol() !== null && $client->protocol() !== $app->protocol) {
                AgentApp::query()->whereKey($app->id)->toBase()->update(['protocol' => $client->protocol()]);
                $app->forceFill(['protocol' => $client->protocol()])->syncOriginalAttribute('protocol');
            }

            return $answer;
        } finally {
            $client->close();
        }
    }
}
