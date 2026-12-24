<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Text\PendingMarks;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * El agente con IA como pieza portable de la agencia (0.31.0, revisión de módulos A3, M22): «Copiar el agente a…», las
 * plantillas de la agencia, los kits de cliente nuevo y «Llevar a mis clientes» (0.94.0).
 *
 * - **Exporta** lo publicado de un cliente con `AgentConfig::snapshot()`, y de eso solo lo que viaja ({@see AgentTravel}, campo por campo):
 *   cómo habla y cómo atiende, las secciones de instrucciones, los procedimientos, los agentes por función y las reglas de a quién va cada
 *   chat, más las preguntas frecuentes y los textos que escribió el equipo. Lo del negocio no sale nunca: la ficha, los cobros, el cupón, su
 *   equipo, las acciones propias (llevan claves de sus sistemas), los archivos y páginas, y lo que el agente aprendió ahí (de los chats, las
 *   reglas aprendidas, la memoria por persona, los casos de prueba). Lo propio que quede en un texto lo cambia {@see OwnData} por su marca.
 * - **Importa** en el **borrador** del agente del destino (`AgentConfig::importDraft`): nunca publica ni lo prende, y lo que no viaja se queda
 *   como lo tenía. Un destino con cambios sin publicar no se toca (se pierden). La biblioteca no tiene borrador: sus preguntas y textos se
 *   agregan solo si el agente del destino está apagado (si ya atiende, empezaría a usarlos sin revisión), sin repetir los
 *   que ya tiene y dentro de los topes del plan. Los permisos de lo que hace el agente (0.90.0) tampoco: `permissions()`.
 */
final class PortableAgent
{
    /** Hasta cuántas preguntas y textos de la biblioteca viajan. */
    public const MAX_KNOWLEDGE = 200;

    private const PREFIXED = '/^[a-z]{1,5}_[0-9A-HJKMNP-TV-Z]{26}$/';

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private readonly AgentConfig $config, private readonly SaveKnowledgeSource $knowledge, private readonly KnowledgeLimits $limits) {}

    /**
     * Lo publicado del agente del espacio de trabajo actual (quien llama fija el contexto). `raw` es lo mismo como está ahí. Con `$draft`, lo
     * que está en el estudio (el borrador encima de lo publicado): así se compara a cada cliente con lo que la agencia le llevó.
     *
     * @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>, warnings: list<string>}
     */
    public function export(Workspace $workspace, bool $draft = false): array
    {
        $this->warnings = [];
        $ids = false;
        $snapshot = $draft ? AgentConfig::draftSnapshot($workspace->id) : AgentConfig::snapshot($workspace->id);
        $knowledge = $this->knowledgeOf($workspace);
        $raw = $snapshot + ['knowledge' => $knowledge];

        $settings = AgentTravel::settings((array) $snapshot['settings']);
        $coupon = $snapshot['settings']['discount_rules']['coupon_code'] ?? null;
        $discount = ($snapshot['settings']['discount_rules']['enabled'] ?? false) === true || $coupon !== null;
        $actions = false;
        $procedures = [];
        foreach ($snapshot['procedures'] as $p) {
            $tools = array_values(array_filter(array_map('strval', (array) ($p['tools'] ?? [])), function (string $tool) use (&$actions): bool {
                if (str_starts_with($tool, 'action_')) {
                    $actions = true;

                    return false;
                }

                return true;
            }));
            $procedures[] = ['tools' => $tools] + AgentTravel::row($p, AgentTravel::PROCEDURE);
        }
        $agents = [];
        foreach ($snapshot['agents'] as $a) {
            // Las acciones de cada agente son claves de las acciones propias del origen: en el destino no existen.
            $actions = $actions || (is_array($a['actions'] ?? null) && $a['actions'] !== []);
            $discount = $discount || (is_array($a['discount_rules'] ?? null) && (($a['discount_rules']['enabled'] ?? false) === true || ($a['discount_rules']['coupon_code'] ?? null) !== null));
            $agents[] = AgentTravel::row($a, AgentTravel::PROFILE);
        }
        if ($discount) {
            $this->warnings[] = __('El descuento del agente no se copia: el cupón es de la tienda de origen. Elígelo en el destino.');
        }
        if ($actions || AgentAction::query()->where('workspace_id', $workspace->id)->exists()) {
            $this->warnings[] = __('Las acciones propias del agente no se copian (llevan claves de los sistemas del cliente): créalas de nuevo en el destino.');
        }

        $item = [
            'schema' => (int) $snapshot['schema'],
            'settings' => $this->clean($settings, $ids),
            'procedures' => $this->clean($procedures, $ids),
            'agents' => $this->clean($agents, $ids),
            'routing' => $this->clean($snapshot['routing'], $ids),
            'knowledge' => $knowledge,
        ];
        $permissions = OwnThings::chosen(AgentSettings::current($workspace->id)->permissions);
        if ($permissions !== []) {
            $item['permissions'] = $permissions;
        }
        if ($ids || array_filter($snapshot['agents'], fn (array $a): bool => ($a['handoff_assignees'] ?? []) !== []) !== []) {
            $this->warnings[] = __('Se quitaron las personas del equipo y otras referencias del cliente de origen (asignaciones y avisos): elígelas de nuevo en el destino.');
        }
        $this->warnings[] = __('La ficha del negocio, los cobros, los horarios y el equipo no viajan: en cada cliente quedan los suyos.');

        $persona = trim((string) ($settings['persona_name'] ?? ''));

        return [
            'name' => $persona !== '' ? __('Agente «:name»', ['name' => $persona]) : __('Agente con IA'),
            'description' => null,
            'raw' => $raw,
            'item' => $item,
            'warnings' => array_values(array_unique($this->warnings)),
        ];
    }

    /**
     * El agente en el borrador del destino (quien llama fija el contexto y abre la transacción).
     *
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string, warnings: list<string>}
     */
    public function import(Workspace $workspace, array $item, User $user, string $name): array
    {
        $warnings = [];
        if (! is_array($item['settings'] ?? null) || ! is_array($item['procedures'] ?? [])) {
            throw ValidationException::withMessages(['payload' => __('La copia del agente no tiene un formato válido.')]);
        }
        if (AgentConfig::hasDraft($workspace->id)) {
            throw ValidationException::withMessages(['workspaces' => __('Este cliente tiene cambios sin publicar en su agente: publícalos o descártalos antes de copiar.')]);
        }
        try {
            $changes = $this->config->importDraft($workspace, AgentTravel::onto(AgentConfig::draftSnapshot($workspace->id), $item), $user->id);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['payload' => __('La copia del agente es de una versión más nueva de la plataforma.')]);
        }
        if ($changes > 0) {
            $warnings[] = __('El agente quedó en borrador: revísalo y publícalo desde su estudio. No se prendió.');
        }
        $warnings = [...$warnings, ...$this->permissions($workspace, OwnThings::chosen((array) ($item['permissions'] ?? [])))];

        $knowledge = array_values(array_filter((array) ($item['knowledge'] ?? []), 'is_array'));
        if ($knowledge !== []) {
            if (AgentSettings::current($workspace->id)->enabled) {
                $warnings[] = __('Las preguntas frecuentes y los textos no se copiaron porque el agente de este cliente ya atiende: agrégalos desde «Lo que sabe».');
            } else {
                $warnings = [...$warnings, ...$this->addKnowledge($workspace, $knowledge, $user)];
            }
        }

        return ['id' => 'agent', 'name' => $name, 'warnings' => $warnings];
    }

    /**
     * Quién autoriza lo que hace el agente (0.90.0, `OwnThings`): dar un cupón, cobrar, cancelar o mover una cita. No pasa por el borrador,
     * así que solo llega a un agente que todavía no atiende, y nunca deja a ese negocio con menos control del que tenía: «La usa sola» la
     * elige alguien de ahí.
     *
     * @param  array<string, string>  $copied
     * @return list<string> advertencias
     */
    private function permissions(Workspace $workspace, array $copied): array
    {
        $settings = AgentSettings::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first() ?? AgentSettings::current($workspace->id);
        $had = OwnThings::chosen($settings->permissions) + OwnThings::untouched();
        $other = array_filter($copied, fn (string $mode, string $key): bool => $mode !== $had[$key], ARRAY_FILTER_USE_BOTH);
        if ($other === []) {
            return [];
        }
        if ($settings->enabled) {
            return [__('Los permisos de lo que hace el agente no se copiaron porque el de este cliente ya atiende: revísalos en Agente → Acciones.')];
        }
        $stricter = array_filter($other, fn (string $mode, string $key): bool => OwnThings::stricter($mode, $had[$key]), ARRAY_FILTER_USE_BOTH);
        if ($stricter !== []) {
            $settings->forceFill(['permissions' => $stricter + (array) ($settings->permissions ?? [])])->save();
        }
        $kept = array_map(OwnThings::name(...), array_keys(array_diff_key($other, $stricter)));

        return $kept === [] ? [] : [trans_choice('{1} «:names» quedó con el permiso que ya tenía este cliente, que es más estricto: cámbialo en Agente → Acciones.|[2,*] :names quedaron con el permiso que ya tenía este cliente, que es más estricto: cámbialos en Agente → Acciones.',
            count($kept), ['names' => implode(', ', $kept)])];
    }

    /**
     * Las preguntas frecuentes y los textos que escribió el equipo. No los archivos ni las páginas, que son del negocio, ni lo que salió de un
     * chat: es lo que el agente aprendió ahí.
     *
     * @return list<array{kind: string, title: string, question: string|null, body: string}>
     */
    private function knowledgeOf(Workspace $workspace): array
    {
        $out = [];
        $files = $learned = 0;
        foreach (KnowledgeSource::query()->where('workspace_id', $workspace->id)->orderBy('created_at')->orderBy('id')->get(['kind', 'title', 'question', 'body', 'from_chat']) as $source) {
            if ((AgentTravel::KNOWLEDGE[$source->kind] ?? AgentTravel::OWN) !== AgentTravel::GO) {
                $files++;
            } elseif ($source->from_chat || count($out) >= self::MAX_KNOWLEDGE) {
                $learned++;
            } else {
                $out[] = ['kind' => $source->kind, 'title' => $source->title, 'question' => $source->question, 'body' => (string) $source->body];
            }
        }
        if ($files > 0) {
            $this->warnings[] = trans_choice('{1} Un archivo o página de la biblioteca no se copia: súbelo en el destino.|[2,*] :count archivos o páginas de la biblioteca no se copian: súbelos en el destino.', $files, ['count' => $files]);
        }
        if ($learned > 0) {
            $this->warnings[] = trans_choice('{1} Una respuesta que el agente aprendió en los chats de ese cliente no se copia.|[2,*] :count respuestas que el agente aprendió en los chats de ese cliente no se copian.', $learned, ['count' => $learned]);
        }

        return $out;
    }

    /**
     * @param  list<array<mixed>>  $knowledge
     * @return list<string> advertencias
     */
    private function addKnowledge(Workspace $workspace, array $knowledge, User $user): array
    {
        $existing = KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('kind', ['faq', 'text'])->get(['kind', 'question', 'body'])
            ->map(fn (KnowledgeSource $s) => self::fingerprint($s->kind, $s->question, (string) $s->body))->flip();
        $added = $full = 0;
        $open = [];
        foreach ($knowledge as $k) {
            $kind = in_array($k['kind'] ?? null, ['faq', 'text'], true) ? (string) $k['kind'] : null;
            $body = trim((string) ($k['body'] ?? ''));
            $question = $kind === 'faq' ? trim((string) ($k['question'] ?? '')) : null;
            if ($kind === null || $body === '' || ($kind === 'faq' && $question === '')) {
                continue;
            }
            // «Escríbenos al [teléfono]» no puede quedar entre lo que el agente contesta (0.94.0).
            if (PendingMarks::in([$question, $body]) !== []) {
                $open[] = '«'.mb_strimwidth($question ?? trim((string) ($k['title'] ?? '')), 0, 60, '…').'»';

                continue;
            }
            $print = self::fingerprint($kind, $question, $body);
            if ($existing->has($print)) {
                continue;
            }
            $words = KnowledgeText::wordCount($body.' '.$question);
            if (! $this->limits->canAddSources($workspace) || ! $this->limits->fitsWords($workspace, $words)) {
                $full++;

                continue;
            }
            $this->knowledge->create($workspace, $kind, ['title' => mb_substr((string) ($k['title'] ?? ''), 0, 200), 'question' => $question, 'body' => $body], null, $user->id);
            $existing->put($print, true);
            $added++;
        }
        $warnings = [];
        if ($added > 0) {
            $warnings[] = trans_choice('{1} Se agregó una pregunta o texto a «Lo que sabe».|[2,*] Se agregaron :count preguntas y textos a «Lo que sabe».', $added, ['count' => $added]);
        }
        if ($open !== []) {
            $warnings[] = trans_choice('{1} :names no se agregó a «Lo que sabe»: menciona algo del negocio de origen (un teléfono, un precio, un enlace…). Escríbela con lo de este cliente.|[2,*] :names no se agregaron a «Lo que sabe»: mencionan algo del negocio de origen (un teléfono, un precio, un enlace…). Escríbelas con lo de este cliente.',
                count($open), ['names' => implode(', ', array_slice($open, 0, 5)).(count($open) > 5 ? '…' : '')]);
        }
        if ($full > 0) {
            $warnings[] = trans_choice('{1} Una pregunta o texto no cupo en el plan del cliente.|[2,*] :count preguntas y textos no cupieron en el plan del cliente.', $full, ['count' => $full]);
        }

        return $warnings;
    }

    private static function fingerprint(string $kind, ?string $question, string $body): string
    {
        return $kind."\n".KnowledgeText::normalize((string) $question)."\n".KnowledgeText::normalize($body);
    }

    /** Quita los IDs del origen (con prefijo o ULID sueltos); `$found` dice si había. Los correos, teléfonos y demás los cambia {@see OwnData}. */
    private function clean(mixed $value, bool &$found): mixed
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                $clean = $this->clean($v, $found);
                if ($isList && $clean === null && $v !== null) {
                    continue;
                }
                $out[$k] = $clean;
            }

            return $isList ? array_values($out) : $out;
        }
        if (is_string($value) && (preg_match(self::PREFIXED, $value) === 1 || PrefixedId::isUlid($value))) {
            $found = true;

            return null;
        }

        return $value;
    }
}
