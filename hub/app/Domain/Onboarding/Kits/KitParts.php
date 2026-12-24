<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Onboarding\Kits\Parts\AgentPart;
use App\Domain\Onboarding\Kits\Parts\FaqsPart;
use App\Domain\Onboarding\Kits\Parts\FieldsPart;
use App\Domain\Onboarding\Kits\Parts\FlowsPart;
use App\Domain\Onboarding\Kits\Parts\KitPart;
use App\Domain\Onboarding\Kits\Parts\LabelsPart;
use App\Domain\Onboarding\Kits\Parts\PipelinePart;
use App\Domain\Onboarding\Kits\Parts\ProceduresPart;
use App\Domain\Onboarding\Kits\Parts\ProfilePart;
use App\Domain\Onboarding\Kits\Parts\QuickRepliesPart;
use App\Domain\Onboarding\Kits\Parts\ServicesPart;
use App\Domain\Onboarding\Kits\Parts\TemplatesPart;
use App\Domain\Onboarding\Kits\Parts\TestsPart;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Las partes de un oficio (0.89.0), en el orden en que se aplican: primero la ficha y el agente, que las demás leen. Aquí está
 * también lo que comparten aplicar y deshacer: uno a la vez por negocio y cada parte en su propia transacción, que guarda lo que
 * hizo junto con lo que anotó. Si una falla, las demás quedan.
 */
final class KitParts
{
    /** @var array<class-string<KitPart>, string> cada parte y el grupo en que se muestra */
    private const PARTS = [
        ProfilePart::class => 'agent', AgentPart::class => 'agent', ProceduresPart::class => 'agent', FaqsPart::class => 'agent',
        PipelinePart::class => 'customers', LabelsPart::class => 'customers', FieldsPart::class => 'customers',
        FlowsPart::class => 'messages', TemplatesPart::class => 'messages', QuickRepliesPart::class => 'messages',
        ServicesPart::class => 'bookings', TestsPart::class => 'agent',
    ];

    /** Lo que se puede elegir en la lista: todas menos los datos del negocio, que se guardan siempre. */
    public const KEYS = ['agent', 'procedures', 'faqs', 'pipeline', 'labels', 'fields', 'flows', 'templates', 'quick_replies', 'services', 'tests'];

    /** @return array<string, array{part: KitPart, group: string}> por su clave */
    public static function all(): array
    {
        $out = [];
        foreach (self::PARTS as $class => $group) {
            $part = app($class);
            $out[$part->key()] = ['part' => $part, 'group' => $group];
        }

        return $out;
    }

    /** ¿El plan de este negocio incluye lo que usa esa parte? */
    public static function included(KitRun $run, KitPart $part): bool
    {
        $module = $part->module();

        return $module === null || $run->context->module($module);
    }

    /**
     * Uno a la vez por negocio: dos toques seguidos, o dos personas, no crean nada dos veces.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function exclusive(Workspace $workspace, Closure $work): mixed
    {
        try {
            return Cache::lock(RedisKey::for($workspace->id, 'kits'), 120)->block(20, $work);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['kit' => __('kits.errors.busy')]);
        }
    }

    /**
     * Corre una parte y guarda en la misma transacción lo que anotó. Si falla, no queda nada de ella ni en los datos ni en el
     * registro, y devuelve qué decirle a la persona.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  string  $error  qué decir si falla por algo nuestro
     * @return array{ok: true, value: T}|array{ok: false, message: string}
     */
    public static function run(KitRun $run, BusinessKit $row, Closure $work, string $error): array
    {
        $copy = clone $run->ledger;
        try {
            $value = DB::transaction(function () use ($run, $row, $work): mixed {
                $value = $work();
                $row->forceFill(['created' => $run->ledger->all(), 'answers' => ['values' => $row->values(), 'before' => $run->ledger->allBefore()]])->save();

                return $value;
            });

            return ['ok' => true, 'value' => $value];
        } catch (Throwable $e) {
            $run->ledger->restore($copy);
            $run->agentChanged();
            $row->refresh();
            if ($e instanceof ValidationException) {
                return ['ok' => false, 'message' => (string) (array_values($e->errors())[0][0] ?? $error)];
            }
            report($e);

            return ['ok' => false, 'message' => $error];
        }
    }
}
