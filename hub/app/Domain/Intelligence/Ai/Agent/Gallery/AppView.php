<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;

/** Una acción hecha desde la lista, para volver a mostrarla en su pantalla (0.90.0): lo que se eligió, nunca una clave. */
final class AppView
{
    /** Con menos letras, ni las últimas cuatro se muestran. */
    private const HINT_MIN = 12;

    /** @return array<string, mixed> */
    public static function of(GalleryApp $app, AgentAction $action): array
    {
        return ['app' => $app->app, 'template' => $app->key, 'icon' => $app->icon, 'setup' => self::setup($action), 'saved' => (object) self::saved($app, $action),
            // La dirección completa está guardada y no se muestra: el editor de siempre lo dice donde se ve el dominio.
            'address_kept' => (string) ($action->hidden_url ?? '') !== '', 'problem' => AppProblem::view($app, $action)];
    }

    /** @return array<string, mixed>|null null si la cambiaron toda con el editor de siempre */
    private static function setup(AgentAction $action): ?array
    {
        $setup = $action->template_setup;
        if ($setup === null) {
            return null;
        }
        $fields = array_column($action->fieldList(), null, 'key');
        if (is_array($setup['columns'] ?? null)) {
            $setup['columns'] = array_map(function (mixed $c) use ($fields): array {
                $source = (string) (((array) $c)['source'] ?? '');

                return str_starts_with($source, 'field:') ? ['source' => 'field', 'field' => $fields[substr($source, 6)] ?? null] + (array) $c : (array) $c;
            }, $setup['columns']);
        }

        return ['inputs' => (object) ($setup['inputs'] ?? []), 'texts' => (object) ($setup['texts'] ?? []), 'columns' => $setup['columns'] ?? []];
    }

    /** @return array<string, string|null> las claves guardadas y, si son largas, cómo terminan: para reconocerlas sin verlas */
    private static function saved(GalleryApp $app, AgentAction $action): array
    {
        $secrets = array_filter($app->inputs, fn (array $i): bool => $i['type'] === 'secret');
        $out = [];
        foreach ($app->inputs as $input) {
            $value = $input['type'] === 'secret' ? (string) ($action->auth_secret ?? '') : ($input['secret'] ? (string) ($action->hidden_url ?? '') : '');
            if ($value !== '') {
                $out[$input['key']] = mb_strlen($value) >= self::HINT_MIN && ($input['type'] !== 'secret' || count($secrets) === 1) ? mb_substr($value, -4) : null;
            }
        }

        return $out;
    }
}
