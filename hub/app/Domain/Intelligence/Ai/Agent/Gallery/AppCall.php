<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionCaller;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\AnswerRows;
use App\Domain\Intelligence\Ai\Agent\Support\AskedSummary;
use stdClass;

/**
 * Lo que cambia en la llamada de una acción de la lista (0.90.0, docs/diseno/conexiones-abiertas.md §3): cómo van los datos del cliente para que
 * esa app no lea otra cosa y cómo se entiende lo que contesta. La llamada la hace `ActionCaller`, como todas.
 *
 * Lo que contestó tal cual no sale de aquí: puede traer columnas que el negocio no dejó decir.
 *
 * @phpstan-import-type AppError from GalleryApp
 */
final class AppCall
{
    private const TITLE_MAX = 60;

    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private readonly GalleryApp $app) {}

    public static function for(AgentAction $action): ?self
    {
        $app = ActionGallery::of($action);

        return $app === null ? null : new self($app);
    }

    /**
     * Los datos como los espera esa app: en un texto, como los lee una persona; sin las letras que ahí son órdenes (`<!channel>` avisa a todo el
     * canal de Slack) y sin comillas que corten una búsqueda.
     *
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    public function vars(array $vars, AgentAction $action): array
    {
        $types = array_column($action->fieldList(), 'type', 'key');
        $quoted = array_column(array_filter($this->app->fields, fn (array $f): bool => $f['quotes']), 'key');
        foreach ($vars as $name => $value) {
            if ($this->app->texts !== [] && $action->template_setup !== null) {
                $value = AskedSummary::seen($value, $types[$name] ?? 'string');
            }
            if (is_string($value) && $this->app->strip !== '') {
                $value = str_replace(mb_str_split($this->app->strip), '', $value);
            }
            $vars[$name] = in_array($name, $quoted, true) ? str_replace('"', '\\"', str_replace('\\', '', ActionTemplate::scalar($value))) : $value;
        }

        return $vars;
    }

    /** El cuerpo sin lo que quedó vacío, si esa app no lo acepta así. */
    public function body(string $json): string
    {
        $data = $this->app->omitEmpty ? json_decode($json) : null;

        return $data === null ? $json : (string) json_encode(self::filled($data) ?? new stdClass, self::FLAGS);
    }

    public function answer(AgentAction $action, int $status, string $raw, int $ms): ActionOutcome
    {
        if (($failed = $this->error($status, $raw, $ms)) !== null) {
            return $failed;
        }
        $said = trim($raw);
        $response = $this->app->response;
        $json = json_decode($said, true);
        $asIs = $action->template_setup !== null;   // si la cambiaron con el editor de siempre, manda lo que eligieron ahí
        if ($response['list'] !== null && $asIs) {
            return $this->listed($action, $json, $ms, $status);
        }
        $values = ($response['none'] && $asIs) || $this->ignored($said, $json) ? [] : ActionCaller::values($action, $raw);
        if ($values === null) {
            return $this->failed('not_json', $ms, $status);
        }
        if ($this->app->kind === 'read' && $values === []) {
            return new ActionOutcome(true, $status, $ms, [__('Resultado') => __('Contestó vacío')], found: false,
                note: 'El sistema del negocio contestó, pero sin ningún dato. Dile que no encontraste esa información, sin inventarla, y ofrécele confirmarla con una persona.');
        }
        $link = $response['open'] === null || ! is_array($json) ? null : $json[$response['open']] ?? null;

        return new ActionOutcome(true, $status, $ms, $values, note: $response['note'], hint: $this->warned($said), link: is_string($link) && str_starts_with($link, 'https://') ? $link : null);
    }

    /** ¿Contestó que no? Hay apps que lo dicen con un 200 (`Accepted`: recibió la pregunta y no la respondió). */
    public function error(int $status, string $raw, int $ms): ?ActionOutcome
    {
        foreach ($this->app->errors as $error) {
            if ($error['on'] === null && self::matches($error, $status, trim($raw))) {
                return self::failure($error, $ms, $status);
            }
        }

        return $status >= 200 && $status < 300 ? null : $this->failed($status >= 500 ? 'http_5xx' : 'http_4xx', $ms, $status);
    }

    /** Falló sin que esa app contestara, o contestó algo que su archivo no conoce. */
    public function failed(string $error, int $ms, ?int $status = null): ActionOutcome
    {
        foreach ($this->app->errors as $known) {
            if ($known['on'] === $error) {
                return self::failure($known, $ms, $status);
            }
        }

        return ActionOutcome::failed($error, $ms, $status, AppProblem::from($this->app, null, $error, $status)->getMessage());
    }

    /**
     * Un dato que esa app no va a aceptar, antes de mandarlo: así el agente lo pregunta otra vez.
     *
     * @param  array<string, mixed>  $values
     * @return array{field: string, message: string, missing: bool}|null
     */
    public function problem(AgentAction $action, array $values): ?array
    {
        $labels = array_column($action->fieldList(), 'label', 'key');
        foreach ($this->app->fields as $f) {
            $value = $values[$f['key']] ?? null;
            if ($f['format'] === 'email' && $value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                return ['field' => $f['key'], 'message' => __('«:label» no es un correo.', ['label' => $labels[$f['key']] ?? $f['label']]), 'missing' => false];
            }
        }

        return null;
    }

    /** Las filas que encontró, con las columnas que el negocio dejó decir y ninguna más. */
    private function listed(AgentAction $action, mixed $json, int $ms, int $status): ActionOutcome
    {
        $items = is_array($json) ? $json[(string) $this->app->response['list']] ?? null : null;
        if (! is_array($items)) {
            return $this->failed('changed', $ms, $status);
        }
        $names = array_values(array_filter(array_map(fn (mixed $c): string => is_array($c) ? (string) ($c['title'] ?? '') : '', (array) ($action->template_setup['columns'] ?? [])), fn (string $n): bool => $n !== ''));
        $rows = [];
        foreach (array_slice(array_values($items), 0, $this->app->response['max']) as $item) {
            $cells = is_array($item) ? (array) ($item[(string) $this->app->response['each']] ?? []) : [];
            $rows[] = array_map(fn (string $name): string => self::cell($cells[$name] ?? null), $names);
        }
        if ($rows === []) {
            return new ActionOutcome(true, $status, $ms, [__('Resultado') => __('No está en la tabla')], found: false,
                note: 'No está en la tabla del negocio con esa palabra. Si se puede llamar de otra forma, búscalo una vez más con ese nombre. Si no, dile que no lo encontraste, sin inventar un dato, y ofrécele confirmarlo con una persona.');
        }
        $note = 'Es lo que dice la tabla del negocio: úsalo tal cual, sin agregar ni calcular cifras. Se buscó por una palabra: mira que sea justo lo que pidió (la medida, el color, la referencia). Si no es, dile que eso no está y ofrécele lo que sí, con su nombre.'
            .(count($rows) >= $this->app->response['max'] ? ' Aquí van '.count($rows).' y puede haber más: no digas que son todas; pídele un dato más y busca otra vez.' : '')
            .(count($rows) > 1 ? ' Son opciones distintas: no las mezcles ni elijas por él.' : '');

        return new ActionOutcome(true, $status, $ms, AnswerRows::values(array_map(fn (string $n): string => mb_substr($n, 0, self::TITLE_MAX), $names), $rows), note: $note.AnswerRows::emptyNote($rows), found: true);
    }

    /** Una celda como texto. De lo que no lo es (un archivo, una persona, el enlace a otro registro) no se dice nada. */
    public static function cell(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? __('Sí') : __('No'),
            is_scalar($value) => trim((string) $value),
            is_array($value) && array_is_list($value) => implode(', ', array_filter(array_map(fn (mixed $v): string => is_scalar($v) && preg_match('/^rec[A-Za-z0-9]{14}$/', (string) $v) !== 1 ? trim((string) $v) : '', $value), fn (string $v): bool => $v !== '')),
            default => '',
        };
    }

    /** @param  AppError  $error */
    private static function matches(array $error, int $status, string $said): bool
    {
        return ($error['status'] === [] || in_array($status, $error['status'], true))
            && ($error['equals'] === null || self::same($said, $error['equals']))
            && ($error['contains'] === [] || array_filter($error['contains'], fn (string $c): bool => str_contains($said, $c)) !== []);
    }

    /** @param  AppError  $error */
    private static function failure(array $error, int $ms, ?int $status): ActionOutcome
    {
        return ActionOutcome::failed($error['fault'], $ms, $status, AppProblem::filled($error['text']), sure: $error['sure'], hint: $error['key']);
    }

    /** «Recibido» no es un dato: ni solo ni en `{"message": "…"}`. */
    private function ignored(string $said, mixed $json): bool
    {
        $only = is_array($json) && count($json) === 1 && is_string(reset($json)) ? (string) reset($json) : $said;

        return array_filter($this->app->response['ignore'], fn (string $i): bool => self::same($only, $i)) !== [];
    }

    private static function same(string $said, string $text): bool
    {
        return strcasecmp(trim($said, " \n\r\t\"."), trim($text, ' .')) === 0;
    }

    private function warned(string $said): ?string
    {
        foreach ($this->app->response['warn'] as $warn) {
            if (str_contains($said, $warn['contains'])) {
                return $warn['key'];
            }
        }

        return null;
    }

    /** Sin lo vacío, ni lo que por eso quedó vacío; null si no quedó nada. */
    private static function filled(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_array($value) && ! $value instanceof stdClass) {
            return $value;
        }
        $all = (array) $value;
        $kept = array_filter(array_map(self::filled(...), $all), fn (mixed $v): bool => $v !== null);

        return $kept === [] && $all !== [] ? null : (is_array($value) ? array_values($kept) : (object) $kept);
    }
}
