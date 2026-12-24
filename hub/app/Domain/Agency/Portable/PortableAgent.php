<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * El agente con IA como pieza portable de la agencia (0.31.0, revisión de módulos A3, M22): «Copiar el agente a…», las
 * plantillas de la agencia y los kits de cliente nuevo.
 *
 * - **Exporta** lo publicado de un cliente con `AgentConfig::snapshot()` (cómo atiende, las secciones de instrucciones, la
 *   ficha, los procedimientos, los agentes por función y las reglas de a quién va cada chat) más las preguntas frecuentes
 *   y los textos de la biblioteca. Sin IDs del origen (personas del equipo, cuentas: se quitan con una advertencia), sin
 *   datos personales (correos y teléfonos de los textos quedan como `[correo]` y `[teléfono]`, los ejemplos de los
 *   procedimientos no viajan) y sin lo que es del negocio de origen: las acciones propias (llevan claves de sus sistemas),
 *   el cupón del descuento, los archivos y páginas de la biblioteca, la memoria por persona, las reglas aprendidas, los
 *   casos de prueba y los turnos.
 * - **Importa** en el **borrador** del agente del destino (`AgentConfig::importDraft`): nunca publica ni lo prende. Un
 *   destino con cambios sin publicar no se toca (se pierden). La biblioteca no tiene borrador: sus preguntas y textos se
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
     * Lo publicado del agente del espacio de trabajo actual (quien llama fija el contexto).
     *
     * @return array{name: string, description: string|null, item: array<string, mixed>, warnings: list<string>}
     */
    public function export(Workspace $workspace): array
    {
        $this->warnings = [];
        $found = ['ids' => false, 'pii' => false];
        $snapshot = AgentConfig::snapshot($workspace->id);

        $settings = (array) $snapshot['settings'];
        $discount = (array) ($settings['discount_rules'] ?? []);
        if (($discount['enabled'] ?? false) === true || ($discount['coupon_code'] ?? null) !== null) {
            $settings['discount_rules'] = ['enabled' => false, 'coupon_code' => null] + $discount;
            $this->warnings[] = __('El descuento del agente llega apagado y sin cupón: el cupón es de la tienda de origen.');
        }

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
            $procedures[] = array_merge($p, ['tools' => $tools, 'example' => '']);
        }
        $agents = [];
        foreach ($snapshot['agents'] as $a) {
            // Las acciones de cada agente son claves de las acciones propias del origen: en el destino no existen.
            if (is_array($a['actions'] ?? null) && $a['actions'] !== []) {
                $actions = true;
                $a['actions'] = [];
            }
            if (is_array($a['discount_rules'] ?? null) && (($a['discount_rules']['enabled'] ?? false) === true || ($a['discount_rules']['coupon_code'] ?? null) !== null)) {
                $a['discount_rules'] = ['enabled' => false, 'coupon_code' => null] + $a['discount_rules'];
                $this->warnings[] = __('El descuento del agente llega apagado y sin cupón: el cupón es de la tienda de origen.');
            }
            $agents[] = $a;
        }
        if ($actions || AgentAction::query()->where('workspace_id', $workspace->id)->exists()) {
            $this->warnings[] = __('Las acciones propias del agente no se copian (llevan claves de los sistemas del cliente): créalas de nuevo en el destino.');
        }

        $item = [
            'schema' => (int) $snapshot['schema'],
            'settings' => $this->clean($settings, $found),
            'procedures' => $this->clean($procedures, $found),
            'agents' => $this->clean($agents, $found),
            'routing' => $this->clean($snapshot['routing'], $found),
            'knowledge' => $this->knowledgeOf($workspace, $found),
        ];
        $permissions = OwnThings::chosen(AgentSettings::current($workspace->id)->permissions);
        if ($permissions !== []) {
            $item['permissions'] = $permissions;
        }
        if ($found['ids']) {
            $this->warnings[] = __('Se quitaron las personas del equipo y otras referencias del cliente de origen (asignaciones y avisos): elígelas de nuevo en el destino.');
        }
        if ($found['pii']) {
            $this->warnings[] = __('Se quitaron correos y teléfonos de los textos del agente: escribe los del cliente donde dice [correo] o [teléfono].');
        }
        $this->warnings[] = __('Revisa la ficha del negocio en el destino: horarios, precios y datos son los del cliente de origen.');

        $persona = trim((string) ($settings['persona_name'] ?? ''));

        return [
            'name' => $persona !== '' ? __('Agente «:name»', ['name' => $persona]) : __('Agente con IA'),
            'description' => null,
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
    public function import(Workspace $workspace, array $item, User $user, string $name, string $from = ''): array
    {
        $warnings = [];
        if (! is_array($item['settings'] ?? null) || ! is_array($item['procedures'] ?? [])) {
            throw ValidationException::withMessages(['payload' => __('La copia del agente no tiene un formato válido.')]);
        }
        if (AgentConfig::hasDraft($workspace->id)) {
            throw ValidationException::withMessages(['workspaces' => __('Este cliente tiene cambios sin publicar en su agente: publícalos o descártalos antes de copiar.')]);
        }
        $snapshot = [
            'schema' => (int) ($item['schema'] ?? 1),
            'settings' => (array) $item['settings'],
            'procedures' => array_values(array_filter((array) ($item['procedures'] ?? []), 'is_array')),
            'agents' => array_values(array_filter((array) ($item['agents'] ?? []), 'is_array')),
            'routing' => (array) ($item['routing'] ?? []),
        ];
        try {
            $changes = $this->config->importDraft($workspace, $snapshot, $user->id, $from);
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
     * Las preguntas frecuentes y los textos (no los archivos ni las páginas, que son del negocio de origen).
     *
     * @param  array{ids: bool, pii: bool}  $found
     * @return list<array{kind: string, title: string, question: string|null, body: string}>
     */
    private function knowledgeOf(Workspace $workspace, array &$found): array
    {
        $out = [];
        $skipped = 0;
        foreach (KnowledgeSource::query()->where('workspace_id', $workspace->id)->orderBy('created_at')->get(['kind', 'title', 'question', 'body']) as $source) {
            if (! in_array($source->kind, ['faq', 'text'], true) || count($out) >= self::MAX_KNOWLEDGE) {
                $skipped++;

                continue;
            }
            $out[] = $this->clean(['kind' => $source->kind, 'title' => $source->title, 'question' => $source->question, 'body' => (string) $source->body], $found);
        }
        if ($skipped > 0) {
            $this->warnings[] = trans_choice('{1} Un archivo o página de la biblioteca no se copia: súbelo en el destino.|[2,*] :count archivos o páginas de la biblioteca no se copian: súbelos en el destino.', $skipped, ['count' => $skipped]);
        }

        /** @var list<array{kind: string, title: string, question: string|null, body: string}> $out */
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
        foreach ($knowledge as $k) {
            $kind = in_array($k['kind'] ?? null, ['faq', 'text'], true) ? (string) $k['kind'] : null;
            $body = trim((string) ($k['body'] ?? ''));
            $question = $kind === 'faq' ? trim((string) ($k['question'] ?? '')) : null;
            if ($kind === null || $body === '' || ($kind === 'faq' && $question === '')) {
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
        if ($full > 0) {
            $warnings[] = trans_choice('{1} Una pregunta o texto no cupo en el plan del cliente.|[2,*] :count preguntas y textos no cupieron en el plan del cliente.', $full, ['count' => $full]);
        }

        return $warnings;
    }

    private static function fingerprint(string $kind, ?string $question, string $body): string
    {
        return $kind."\n".KnowledgeText::normalize((string) $question)."\n".KnowledgeText::normalize($body);
    }

    /**
     * Quita los IDs del origen (con prefijo o ULID sueltos) y los correos y teléfonos de los textos; `$found` dice
     * qué se quitó.
     *
     * @param  array{ids: bool, pii: bool}  $found
     */
    private function clean(mixed $value, array &$found): mixed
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
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match(self::PREFIXED, $value) === 1 || PrefixedId::isUlid($value)) {
            $found['ids'] = true;

            return null;
        }
        $clean = (string) PiiScrubber::scrub($value);
        if ($clean !== $value) {
            $found['pii'] = true;
        }

        return $clean;
    }
}
