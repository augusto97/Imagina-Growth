<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use RuntimeException;

/**
 * Por qué no funcionó una acción de la lista y con qué se arregla (0.90.0, docs/diseno/conexiones-abiertas.md §3): lo que dice el archivo de esa
 * app para lo que contestó o, si no lo conoce, lo que se sabe de cualquiera. Nunca lo que contestó tal cual.
 *
 * `fix` es lo que hay que tocar: `key` (la clave), `address` (la dirección), `choose` (lo que se eligió de una lista), `columns`, `text` (el
 * mensaje), `share` (un paso en esa app) o `retry` (probar otra vez).
 */
final class AppProblem extends RuntimeException
{
    public function __construct(public readonly string $reason, string $text, public readonly string $fix)
    {
        parent::__construct($text);
    }

    public static function of(GalleryApp $app, ActionOutcome $outcome): self
    {
        return self::from($app, $outcome->hint, (string) $outcome->error, $outcome->httpStatus);
    }

    /**
     * Lo que le pasa a una que falló en un chat, o null si está bien.
     *
     * @return array{reason: string, text: string, fix: string}|null
     */
    public static function view(GalleryApp $app, AgentAction $action): ?array
    {
        return $action->down_since === null ? null : self::from($app, $action->fail_hint, (string) $action->fail_error, $action->fail_status)->toArray();
    }

    /** @return array{reason: string, text: string, fix: string} */
    public function toArray(): array
    {
        return ['reason' => $this->reason, 'text' => $this->getMessage(), 'fix' => $this->fix];
    }

    public static function from(GalleryApp $app, ?string $hint, string $error, ?int $status): self
    {
        $known = $app->error($hint);
        if ($known !== null) {
            return new self($known['key'], self::filled($known['text']), $known['fix'] ?? 'retry');
        }
        $fault = ActionHealth::faultOf($error, $status) ?? 'refused';
        $secret = array_filter($app->inputs, fn (array $i): bool => $i['type'] === 'secret') !== [];
        $address = array_filter($app->inputs, fn (array $i): bool => $i['type'] === 'address') !== [];
        $say = ['app' => $app->app, 'code' => $status === null ? '' : ' ('.$status.')'];
        [$text, $fix] = match ($fault) {
            'timeout' => [__(':app tardó más de :seconds segundos en contestar. Suele pasar en unos minutos.', $say), 'retry'],
            'connection' => $address ? [__('No pudimos conectarnos con :app. Revisa que la dirección esté completa; si está bien, suele volver en unos minutos.', $say), 'address']
                : [__('No pudimos conectarnos con :app. Suele volver en unos minutos.', $say), 'retry'],
            'unsafe_url' => [__('No encontramos esa dirección en internet. Cópiala otra vez de :app y pégala aquí.', $say), $address ? 'address' : 'retry'],
            'http_5xx' => [__(':app tuvo un problema al contestar:code. Suele volver en unos minutos.', $say), 'retry'],
            'auth' => $secret ? [__(':app no nos dejó entrar:code. Revisa la clave y los permisos que le diste.', $say), 'key'] : [__(':app no nos dejó entrar:code. Revisa la dirección.', $say), $address ? 'address' : 'retry'],
            'unpaid' => [__(':app dice que hay un pago pendiente:code. Revisa si esa cuenta está al día.', $say), 'retry'],
            'busy' => [__(':app está recibiendo más de lo que acepta:code. Vuelve a intentarlo en un momento.', $say), 'retry'],
            'no_result' => [__(':app no alcanzó a confirmar. Mira allá si quedó hecho antes de repetirlo.', $say), 'retry'],
            'not_json', 'too_large' => [__(':app contestó algo que no se entiende o con demasiados datos. Haz que conteste corto, como en el ejemplo.', $say), 'retry'],
            default => [__(':app no aceptó lo que le mandamos:code. Repasa los pasos y prueba otra vez.', $say), 'retry'],
        };

        return new self($fault, self::filled($text), $fix);
    }

    /** Los segundos que se espera una respuesta, donde el texto los dice. */
    public static function filled(string $text): string
    {
        return str_replace(':seconds', (string) max(1, (int) config('igr-ai.actions.timeout_seconds', 8)), $text);
    }
}
