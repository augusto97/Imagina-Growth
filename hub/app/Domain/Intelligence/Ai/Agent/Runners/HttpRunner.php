<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Gallery\ActionGallery;
use App\Domain\Intelligence\Ai\Agent\Gallery\AppCall;
use App\Domain\Intelligence\Ai\Agent\Gallery\AppProblem;
use App\Domain\Intelligence\Ai\Agent\Gallery\AppView;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionCaller;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\AskedSummary;

/**
 * La acción de siempre: una llamada a un sistema del negocio (`ActionCaller`, 0.22.0). Si salió de la lista (0.90.0, `Gallery\ActionGallery`), la
 * llamada es la misma y aquí se suma lo que se sabe de esa app: cómo se llama, qué confirma el cliente y qué revisar si falla.
 */
final class HttpRunner extends FieldsRunner
{
    public function __construct(private readonly ActionCaller $caller) {}

    public function type(): string
    {
        return 'http';
    }

    public function values(AgentAction $action, array $input): array
    {
        [$values, $problem] = parent::values($action, $input);

        return [$values, $problem ?? AppCall::for($action)?->problem($action, $values)];
    }

    public function summary(ActionCall $call): string
    {
        $intro = ActionGallery::of($call->action)?->confirm;

        return $intro === null || ActionTemplate::text((string) $call->action->confirm_template, $call->vars) !== '' ? parent::summary($call) : AskedSummary::text($intro, $call);
    }

    /** Un valor `.` o `..` cambiaría la ruta de la llamada (0.67.0, seguridad E10): no se llama. */
    public function refuses(ActionCall $call): ?string
    {
        return ActionTemplate::dotSegment($call->action->callUrl(), $call->vars) !== null ? 'unsafe_url' : null;
    }

    public function preview(ActionCall $call): array
    {
        $spec = $call->action->requestSpec();
        $app = AppCall::for($call->action);
        $vars = $app === null ? $call->vars : $app->vars($call->vars, $call->action);
        $body = $spec['method'] !== 'GET' && $spec['body'] !== null ? ActionTemplate::body($spec['body'], $vars) : null;

        // La dirección que es una clave se ve sin ella (`AgentAction::callUrl`).
        return ['method' => $spec['method'], 'url' => ActionTemplate::url($spec['url'], $vars), 'body' => $body === null || $app === null ? $body : $app->body($body)];
    }

    public function run(ActionCall $call): ActionOutcome
    {
        return $this->caller->call($call->action, $call->vars, $call->runId, $call->useTestUrl, AppCall::for($call->action));
    }

    public function system(AgentAction $action): string
    {
        if (($app = ActionGallery::of($action)) !== null) {
            return $app->app;
        }
        $host = parse_url($action->requestSpec()['url'], PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : __('Tu sistema');
    }

    public function check(AgentAction $action): string
    {
        if (($app = ActionGallery::of($action)) !== null) {
            return AppProblem::from($app, $action->fail_hint, (string) $action->fail_error, $action->fail_status)->getMessage();
        }
        $data = ['system' => $this->system($action), 'code' => (string) $action->fail_status];
        $seconds = max(1, (int) config('igr-ai.actions.timeout_seconds', 8));

        return match ($action->fail_error) {
            'timeout' => __(':system tardó más de :seconds segundos en contestar. Revisa si está lento o avísale a quien lo maneja.', $data + ['seconds' => $seconds]),
            'connection' => __('No pudimos conectarnos con :system. Revisa que esté encendido y que la dirección sea la correcta.', $data),
            'unsafe_url' => __('No encontramos :system en internet. Revisa si cambió la dirección o si se venció el dominio.', $data),
            'http_5xx' => __(':system responde con un error interno (:code). Avísale a quien lo maneja: la falla está allá.', $data),
            'auth' => $action->fail_status === 403
                ? __(':system no nos dejó entrar (:code). Revisa que la clave tenga permiso para esto o pídele a quien lo maneja que nos deje pasar.', $data)
                : __(':system rechazó la clave (:code). Revisa si se venció o la cambiaron y pon la nueva.', $data),
            'unpaid' => __(':system dice que hay un pago pendiente (:code). Revisa si la suscripción de ese sistema está al día.', $data),
            'busy' => __(':system recibe más llamadas de las que acepta (:code). Pídele a quien lo maneja que suba ese límite.', $data),
            'changed' => (int) $action->fail_status < 400
                ? __(':system nos manda a otra dirección (:code). Revisa si cambió y pon la nueva.', $data)
                : __(':system ya no acepta la llamada como está (:code). Pregúntale a quien lo maneja qué cambió y ajusta la acción.', $data),
            'not_json' => __(':system contestó algo que no se entiende, por ejemplo una página de mantenimiento. Avísale a quien lo maneja.', $data),
            'too_large' => __(':system contestó con demasiados datos (más de :kb KB). Pídele a quien lo maneja una respuesta más corta.',
                $data + ['kb' => (int) round(max(1024, (int) config('igr-ai.actions.max_response_bytes', 256 * 1024)) / 1024)]),
            default => __(':system no está contestando bien. Avísale a quien lo maneja.', $data),
        };
    }

    public function present(AgentAction $action): array
    {
        $app = ActionGallery::of($action);

        return $app === null ? [] : AppView::of($app, $action);
    }
}
