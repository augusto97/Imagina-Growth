<?php

declare(strict_types=1);

namespace App\Domain\Segments\Definition;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Segments\Models\Segment;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * Valida y normaliza el AST de un segmento (hub/CLAUDE.md §6) con mensajes
 * claros en español. Debe correr con el espacio de trabajo activo: revisa los
 * atributos personalizados y las referencias a otros segmentos.
 */
final class DefinitionValidator
{
    public const MAX_DEPTH = 4;

    public const MAX_CONDITIONS = 40;

    private const COUNT_OPS = ['count_gte', 'count_lte', 'count_eq', 'ever', 'never'];

    private const PROP_PATH = '/^[a-z_][a-z0-9_]{0,40}(\.[a-z_][a-z0-9_]{0,40}){0,3}$/';

    /** @var array<string, string> */
    private array $errors = [];

    private int $leaves = 0;

    public function __construct(private readonly SchemaRegistry $schemas) {}

    /**
     * @param  array<mixed>  $definition
     * @return array<string, mixed> el AST normalizado
     *
     * @throws InvalidDefinition
     */
    public function validate(array $definition, ?string $selfSegmentId = null): array
    {
        $this->errors = [];
        $this->leaves = 0;
        $normalized = $this->group($definition, '', 1, $selfSegmentId);
        $this->finish();

        return $normalized;
    }

    /** @throws InvalidDefinition */
    private function finish(): void
    {
        if ($this->leaves === 0 && $this->errors === []) {
            $this->errors['conditions'] = __('Agrega al menos una condición.');
        }
        if ($this->leaves > self::MAX_CONDITIONS) {
            $this->errors[''] = __('Un grupo puede tener como máximo :max condiciones.', ['max' => self::MAX_CONDITIONS]);
        }
        if ($this->errors !== []) {
            throw new InvalidDefinition($this->errors);
        }
    }

    /**
     * @param  array<mixed>  $node
     * @return array<string, mixed>
     */
    private function group(array $node, string $path, int $depth, ?string $self): array
    {
        if ($depth > self::MAX_DEPTH) {
            $this->fail($path, __('Los grupos pueden anidarse hasta :max niveles.', ['max' => self::MAX_DEPTH]));

            return [];
        }
        $op = $node['op'] ?? 'and';
        if (! in_array($op, ['and', 'or'], true)) {
            $this->fail($this->join($path, 'op'), __('El grupo debe ser «y» (and) u «o» (or).'));
        }
        $conditions = $node['conditions'] ?? null;
        if (! is_array($conditions) || ! array_is_list($conditions)) {
            $this->fail($this->join($path, 'conditions'), __('El grupo no tiene condiciones.'));

            return ['op' => $op, 'conditions' => []];
        }
        $out = [];
        foreach ($conditions as $i => $child) {
            $childPath = $this->join($path, 'conditions.'.$i);
            if (! is_array($child)) {
                $this->fail($childPath, __('Condición inválida.'));

                continue;
            }
            $out[] = isset($child['op']) && ! isset($child['type'])
                ? $this->group($child, $childPath, $depth + 1, $self)
                : $this->condition($child, $childPath, $self);
        }
        if ($out === [] && $depth > 1) {
            $this->fail($this->join($path, 'conditions'), __('El grupo está vacío.'));
        }

        $group = ['op' => $op, 'conditions' => $out];
        if (($node['negate'] ?? false) === true) {
            $group['negate'] = true;
        }

        return $group;
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function condition(array $c, string $path, ?string $self): array
    {
        $this->leaves++;
        $type = $c['type'] ?? null;

        return match ($type) {
            'attribute' => $this->attribute($c, $path),
            'purchase' => $this->purchase($c, $path),
            'event' => $this->event($c, $path),
            'cart' => $this->cart($c, $path),
            'prediction' => $this->prediction($c, $path),
            'consent' => $this->consent($c, $path),
            'segment' => $this->segmentRef($c, $path, $self),
            'messaging' => $this->messaging($c, $path),
            'loyalty' => $this->loyalty($c, $path),
            'lead' => $this->lead($c, $path),
            'service' => $this->service($c, $path),
            'chat' => $this->chat($c, $path),
            'case' => $this->case($c, $path),
            default => $this->later($this->join($path, 'type'), __('Tipo de condición desconocido.')),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function later(string $path, string $message): array
    {
        $this->fail($path, $message);

        return [];
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function attribute(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        if (str_starts_with($field, 'custom.')) {
            return $this->customAttribute($c, $path, substr($field, 7));
        }
        $def = Fields::ATTRIBUTES[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Atributo desconocido.'));

            return ['type' => 'attribute'];
        }

        // Los tipos de «¿Quién es?» incluyen los propios del espacio de trabajo.
        $values = $field === 'relationship' ? ContactRelationship::keys() : ($def['values'] ?? null);

        return ['type' => 'attribute', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], $values);
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function customAttribute(array $c, string $path, string $key): array
    {
        if (! preg_match('/^[a-z0-9_]{1,64}$/', $key)) {
            $this->fail($this->join($path, 'field'), __('Atributo personalizado inválido.'));

            return ['type' => 'attribute'];
        }
        $def = DB::table('custom_attribute_defs')
            ->where('workspace_id', app(CurrentWorkspace::class)->id())
            ->where('key', $key)
            ->first(['type', 'options', 'is_sensitive']);
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('El atributo personalizado «:key» no existe.', ['key' => $key]));

            return ['type' => 'attribute'];
        }
        if ((bool) $def->is_sensitive) {
            // cumplimiento.md §2: un atributo sensible no se usa en segmentos de marketing.
            $this->fail($this->join($path, 'field'), __('El atributo «:key» está marcado como sensible y no se puede usar en grupos de clientes.', ['key' => $key]));

            return ['type' => 'attribute'];
        }
        $options = json_decode((string) ($def->options ?? 'null'), true);
        $values = is_array($options)
            ? array_values(array_map(fn ($o) => is_array($o) ? (string) ($o['value'] ?? '') : (is_scalar($o) ? (string) $o : ''), $options))
            : null;

        return ['type' => 'attribute', 'field' => 'custom.'.$key, 'custom_type' => Fields::customType((string) $def->type)]
            + $this->operatorValue($c, $path, Fields::customType((string) $def->type), $values);
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function purchase(array $c, string $path): array
    {
        if (isset($c['field'])) {
            $field = is_string($c['field']) ? $c['field'] : '';
            $def = Fields::PURCHASE_FIELDS[$field] ?? null;
            if ($def === null) {
                $this->fail($this->join($path, 'field'), __('Dato de compra desconocido.'));

                return ['type' => 'purchase'];
            }
            $out = ['type' => 'purchase', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], null);
            if (isset($c['window'])) {
                if (! in_array($field, ['orders_count', 'total_spent'], true)) {
                    $this->fail($this->join($path, 'window'), __('La ventana de tiempo solo aplica al número de pedidos y al gasto total.'));
                } else {
                    $out['window'] = $this->window($c['window'], $this->join($path, 'window'));
                }
            }

            return $out;
        }

        $scope = $c['scope'] ?? 'any';
        if (! in_array($scope, ['any', 'product', 'category', 'brand', 'coupon', 'payment_method'], true)) {
            $this->fail($this->join($path, 'scope'), __('Alcance de compra inválido.'));
            $scope = 'any';
        }
        $ids = $c['ids'] ?? [];
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 500) {
            $this->fail($this->join($path, 'ids'), __('La lista de opciones no es válida.'));
            $ids = [];
        }
        $ids = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? mb_substr(trim((string) $v), 0, 120) : '', $ids), fn ($v) => $v !== ''));
        if ($ids === [] && in_array($scope, ['product', 'category', 'brand', 'payment_method'], true)) {
            $this->fail($this->join($path, 'ids'), __('Elige al menos una opción.'));
        }

        return ['type' => 'purchase', 'scope' => $scope, 'ids' => $ids] + $this->countOperator($c, $path)
            + (isset($c['window']) ? ['window' => $this->window($c['window'], $this->join($path, 'window'))] : []);
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function event(array $c, string $path): array
    {
        $event = is_string($c['event'] ?? null) ? $c['event'] : '';
        if (! $this->schemas->isKnownEvent($event)) {
            $this->fail($this->join($path, 'event'), __('El evento «:event» no existe en el catálogo.', ['event' => mb_substr($event, 0, 64)]));
        }
        $filters = [];
        $rawFilters = $c['filters'] ?? [];
        if (! is_array($rawFilters) || ! array_is_list($rawFilters) || count($rawFilters) > 5) {
            $this->fail($this->join($path, 'filters'), __('Se permiten hasta 5 filtros por evento.'));
            $rawFilters = [];
        }
        foreach ($rawFilters as $i => $f) {
            $fp = $this->join($path, 'filters.'.$i);
            $prop = is_array($f) && is_string($f['prop'] ?? null) ? $f['prop'] : '';
            if (! preg_match(self::PROP_PATH, $prop)) {
                $this->fail($this->join($fp, 'prop'), __('Propiedad inválida.'));

                continue;
            }
            $op = is_array($f) ? ($f['operator'] ?? 'eq') : 'eq';
            if (! in_array($op, ['eq', 'neq', 'in', 'contains'], true)) {
                $this->fail($this->join($fp, 'operator'), __('Operador inválido.'));

                continue;
            }
            $value = $f['value'] ?? null;
            if ($op === 'in') {
                if (! is_array($value) || $value === [] || count($value) > 200) {
                    $this->fail($this->join($fp, 'value'), __('Elige al menos un valor.'));

                    continue;
                }
                $value = array_values(array_map(fn ($v) => mb_substr((string) (is_scalar($v) ? $v : ''), 0, 300), $value));
            } elseif (! is_scalar($value) || (string) $value === '') {
                $this->fail($this->join($fp, 'value'), __('Escribe un valor.'));

                continue;
            } else {
                $value = mb_substr((string) $value, 0, 300);
            }
            $filters[] = ['prop' => $prop, 'operator' => $op, 'value' => $value];
        }
        $measure = $c['measure'] ?? 'events';
        if (! in_array($measure, ['events', 'sessions', 'days'], true)) {
            $this->fail($this->join($path, 'measure'), __('Medida inválida.'));
            $measure = 'events';
        }

        return ['type' => 'event', 'event' => $event, 'filters' => $filters, 'measure' => $measure] + $this->countOperator($c, $path)
            + (isset($c['window']) ? ['window' => $this->window($c['window'], $this->join($path, 'window'))] : []);
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function cart(array $c, string $path): array
    {
        if (($c['operator'] ?? 'abandoned') !== 'abandoned') {
            $this->fail($this->join($path, 'operator'), __('Operador inválido.'));
        }
        $window = isset($c['window']) ? $this->window($c['window'], $this->join($path, 'window')) : ['kind' => 'last_days', 'days' => 7];
        if (($window['kind'] ?? null) === 'ever') {
            $this->fail($this->join($path, 'window'), __('Elige una ventana de tiempo para el carrito abandonado.'));
        }

        return ['type' => 'cart', 'operator' => 'abandoned', 'window' => $window];
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function prediction(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        $def = Fields::PREDICTIONS[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Predicción desconocida.'));

            return ['type' => 'prediction'];
        }

        return ['type' => 'prediction', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], $def['values'] ?? null);
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function consent(array $c, string $path): array
    {
        $channel = $c['channel'] ?? null;
        if (! in_array($channel, ['email', 'whatsapp', 'sms'], true)) {
            $this->fail($this->join($path, 'channel'), __('Canal inválido.'));
            $channel = 'email';
        }
        $purpose = $c['purpose'] ?? 'marketing';
        if (! in_array($purpose, ['marketing', 'transactional'], true)) {
            $this->fail($this->join($path, 'purpose'), __('Finalidad inválida.'));
            $purpose = 'marketing';
        }
        $status = $c['status'] ?? 'granted';
        if (! in_array($status, ['granted', 'not_granted'], true)) {
            $this->fail($this->join($path, 'status'), __('Estado inválido.'));
            $status = 'granted';
        }

        return ['type' => 'consent', 'channel' => $channel, 'purpose' => $purpose, 'status' => $status];
    }

    /**
     * Mensajería (Fase 2): recibió, abrió, leyó, hizo clic o respondió, por
     * canal, tipo, flujo o campaña, con conteo y ventana; o el puntaje de
     * interacción (Fields::ENGAGEMENT_DAYS).
     *
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function messaging(array $c, string $path): array
    {
        $action = $c['action'] ?? 'received';
        if ($action === 'engagement') {
            $op = $c['operator'] ?? null;
            if (! is_string($op) || ! in_array($op, Fields::ENGAGEMENT_OPS, true)) {
                $this->fail($this->join($path, 'operator'), __('Operador inválido para el puntaje de interacción.'));

                return ['type' => 'messaging', 'action' => 'engagement', 'operator' => 'gte', 'value' => 0];
            }
            $out = ['type' => 'messaging', 'action' => 'engagement'] + $this->operatorValue($c, $path, 'number', null);
            foreach ((array) ($out['value'] ?? []) as $v) {
                if (is_float($v) && ($v < 0 || $v > 100)) {
                    $this->fail($this->join($path, 'value'), __('El puntaje de interacción va de 0 a 100.'));
                }
            }

            return $out;
        }
        if (! is_string($action) || ! isset(Fields::MESSAGE_ACTIONS[$action])) {
            $this->fail($this->join($path, 'action'), __('Elige qué hizo con el mensaje: recibió, abrió, leyó, hizo clic o respondió.'));
            $action = 'received';
        }
        $channel = $c['channel'] ?? 'any';
        if (! in_array($channel, Fields::MESSAGE_CHANNELS, true)) {
            $this->fail($this->join($path, 'channel'), __('Canal inválido.'));
            $channel = 'any';
        }
        if ($action === 'opened' && in_array($channel, ['whatsapp', 'sms'], true)) {
            $this->fail($this->join($path, 'action'), __('Las aperturas solo se miden en el correo; en WhatsApp usa «leyó».'));
        }
        if ($action === 'read' && in_array($channel, ['email', 'sms'], true)) {
            $this->fail($this->join($path, 'action'), __('«Leyó» se mide en WhatsApp; en el correo usa «abrió».'));
        }
        $kind = $c['kind'] ?? 'any';
        if (! in_array($kind, ['any', 'marketing'], true)) {
            $this->fail($this->join($path, 'kind'), __('Tipo de mensaje inválido.'));
            $kind = 'any';
        }
        $out = ['type' => 'messaging', 'action' => $action, 'channel' => $channel, 'kind' => $kind];
        foreach (['flow_id' => [Flow::class, Flow::ID_PREFIX, __('La automatización no existe.')], 'campaign_id' => [Campaign::class, Campaign::ID_PREFIX, __('La campaña no existe.')]] as $key => [$model, $prefix, $message]) {
            $raw = $c[$key] ?? null;
            if ($raw === null || $raw === '') {
                continue;
            }
            $id = is_string($raw) ? PrefixedId::decode($prefix, $raw) : null;
            if ($id === null || ! $model::query()->whereKey($id)->exists()) {
                $this->fail($this->join($path, $key), $message);

                continue;
            }
            $out[$key] = $raw;
        }
        if (isset($out['flow_id'], $out['campaign_id'])) {
            $this->fail($this->join($path, 'campaign_id'), __('Filtra por una automatización o por una campaña, no por las dos.'));
        }

        return $out + $this->countOperator($c, $path)
            + (isset($c['window']) ? ['window' => $this->window($c['window'], $this->join($path, 'window'))] : []);
    }

    /**
     * Fidelización (Fase 3): nivel VIP, puntos, saldo, puntos por vencer y referidos.
     *
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function loyalty(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        $def = Fields::LOYALTY_FIELDS[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Dato de fidelización desconocido.'));

            return ['type' => 'loyalty'];
        }
        $op = $c['operator'] ?? null;
        if (! is_string($op) || ! in_array($op, $def['operators'], true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido para este campo.'));

            return ['type' => 'loyalty', 'field' => $field, 'operator' => $def['operators'][0]];
        }
        if ($field === 'tier') {
            return ['type' => 'loyalty', 'field' => 'tier'] + $this->tierValue($op, $c['value'] ?? null, $this->join($path, 'value'));
        }
        if ($field === 'points_expiring') {
            return ['type' => 'loyalty', 'field' => $field] + $this->operatorValue($c, $path, 'date', null);
        }

        return ['type' => 'loyalty', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], null);
    }

    /**
     * Leads (Fase 5, M18): tiene un lead (abierto) o alguno de sus leads cumple la condición.
     *
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function lead(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        $def = Fields::LEAD_FIELDS[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Dato de leads desconocido.'));

            return ['type' => 'lead'];
        }
        $op = $c['operator'] ?? null;
        if (! is_string($op) || ! in_array($op, $def['operators'], true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido para este campo.'));

            return ['type' => 'lead', 'field' => $field, 'operator' => $def['operators'][0]];
        }

        return ['type' => 'lead', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], $def['values'] ?? null);
    }

    /**
     * Citas (Fase 5, M18): tiene una cita próxima, alguna vez agendó o alguna de sus citas
     * cumple la condición.
     *
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function service(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        $def = Fields::SERVICE_FIELDS[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Dato de citas desconocido.'));

            return ['type' => 'service'];
        }
        $op = $c['operator'] ?? null;
        if (! is_string($op) || ! in_array($op, $def['operators'], true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido para este campo.'));

            return ['type' => 'service', 'field' => $field, 'operator' => $def['operators'][0]];
        }

        return ['type' => 'service', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], $def['values'] ?? null);
    }

    /**
     * Casos (0.94.0, M19): tiene uno abierto o abrió uno en los últimos N días.
     *
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function case(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        $def = Fields::CASE_FIELDS[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Dato de los casos desconocido.'));

            return ['type' => 'case'];
        }
        $op = $c['operator'] ?? null;
        if (! is_string($op) || ! in_array($op, $def['operators'], true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido para este campo.'));

            return ['type' => 'case', 'field' => $field, 'operator' => $def['operators'][0]];
        }

        return ['type' => 'case', 'field' => $field] + $this->operatorValue($c, $path, $def['type'], null);
    }

    /**
     * Grupos según los chats (0.32.0, K5): escribió por un canal (conteo y ventana), intención, tema, etiqueta, lo
     * atendió la IA, calificación (1 a 5) o «preguntó por comprar y no compró en N días».
     *
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function chat(array $c, string $path): array
    {
        $field = is_string($c['field'] ?? null) ? $c['field'] : '';
        $def = Fields::CHAT_FIELDS[$field] ?? null;
        if ($def === null) {
            $this->fail($this->join($path, 'field'), __('Dato de los chats desconocido.'));

            return ['type' => 'chat'];
        }
        $out = ['type' => 'chat', 'field' => $field];
        $window = isset($c['window']) && $field !== 'label' ? ['window' => $this->window($c['window'], $this->join($path, 'window'))] : [];
        if ($field === 'wrote') {
            $channel = $c['channel'] ?? 'any';
            if (! in_array($channel, Fields::CHAT_CHANNELS, true)) {
                $this->fail($this->join($path, 'channel'), __('Canal inválido.'));
                $channel = 'any';
            }

            return $out + ['channel' => $channel] + $this->countOperator($c, $path) + $window;
        }
        if ($field === 'asked_no_purchase') {
            $days = $c['value'] ?? null;
            $days = is_int($days) || (is_string($days) && ctype_digit($days)) ? (int) $days : 0;
            if ($days < 1 || $days > Fields::ASKED_MAX_DAYS) {
                $this->fail($this->join($path, 'value'), __('Escribe un número de días entre 1 y :max.', ['max' => Fields::ASKED_MAX_DAYS]));
            }

            return $out + ['operator' => 'days', 'value' => $days] + $window;
        }
        $op = $c['operator'] ?? null;
        if (! is_string($op) || ! in_array($op, $def['operators'], true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido para este campo.'));

            return $out + ['operator' => $def['operators'][0]];
        }
        if ($field === 'topic') {
            $value = $c['value'] ?? null;
            $list = is_array($value) ? array_values(array_unique(array_filter($value, 'is_string'))) : [];
            $ids = array_values(array_filter(array_map(fn (string $v) => PrefixedId::decode(ConversationTopic::ID_PREFIX, $v), $list)));
            if ($list === [] || count($list) > 50) {
                $this->fail($this->join($path, 'value'), __('Elige al menos un tema.'));
            } elseif (count($ids) !== count($list) || ConversationTopic::query()->whereKey($ids)->count() !== count($ids)) {
                $this->fail($this->join($path, 'value'), __('Hay temas que ya no existen.'));
            }

            return $out + ['operator' => $op, 'value' => $list] + $window;
        }
        if ($field === 'outcome') {
            // Cómo terminó (0.88.0): también los archivados, que algún chat tiene. Uno que el negocio ya no tiene se quita solo.
            $known = array_map('strval', array_keys(CloseOutcomes::map(app(CurrentWorkspace::class)->get())));
            $list = array_values(array_intersect($known, array_filter((array) ($c['value'] ?? []), 'is_string')));
            if ($list === []) {
                $this->fail($this->join($path, 'value'), __('Elige al menos un resultado.'));
            }

            return $out + ['operator' => $op, 'value' => $list] + $window;
        }
        $out += $this->operatorValue($c, $path, $def['type'], $def['values'] ?? null);
        if ($field === 'rating') {
            foreach ((array) ($out['value'] ?? []) as $v) {
                if (is_float($v) && ($v < 1 || $v > 5)) {
                    $this->fail($this->join($path, 'value'), __('La calificación va de 1 a 5.'));
                }
            }
        }

        return $out + $window;
    }

    /** @return array{operator: string, value?: string|list<string>} */
    private function tierValue(string $op, mixed $value, string $path): array
    {
        if (in_array($op, ['is_set', 'is_not_set'], true)) {
            return ['operator' => $op];
        }
        $list = $op === 'at_least' ? [$value] : (is_array($value) ? array_values($value) : []);
        $ids = [];
        foreach ($list as $raw) {
            $id = is_string($raw) ? PrefixedId::decode(LoyaltyTier::ID_PREFIX, $raw) : null;
            if ($id !== null) {
                $ids[(string) $raw] = $id;
            }
        }
        if ($ids === [] || count($ids) !== count($list) || count($ids) > 50) {
            $this->fail($path, $op === 'at_least' ? __('Elige un nivel.') : __('Elige al menos un nivel.'));

            return ['operator' => $op, 'value' => $op === 'at_least' ? '' : []];
        }
        if (LoyaltyTier::query()->whereKey(array_values($ids))->count() !== count($ids)) {
            $this->fail($path, __('Ese nivel ya no existe en el programa de fidelización.'));
        }
        $publicIds = array_map('strval', array_keys($ids));

        return ['operator' => $op, 'value' => $op === 'at_least' ? $publicIds[0] : $publicIds];
    }

    /**
     * @param  array<mixed>  $c
     * @return array<string, mixed>
     */
    private function segmentRef(array $c, string $path, ?string $self): array
    {
        $publicId = is_string($c['segment_id'] ?? null) ? $c['segment_id'] : null;
        $id = PrefixedId::decode(Segment::ID_PREFIX, $publicId);
        $operator = $c['operator'] ?? 'in';
        if (! in_array($operator, ['in', 'not_in'], true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido.'));
        }
        if ($id === null || ! Segment::query()->whereKey($id)->exists()) {
            $this->fail($this->join($path, 'segment_id'), __('El grupo no existe.'));

            return ['type' => 'segment'];
        }
        if ($self !== null && $this->references($id, $self, 0)) {
            $this->fail($this->join($path, 'segment_id'), __('Un grupo no puede depender de sí mismo.'));
        }

        return ['type' => 'segment', 'segment_id' => (string) $publicId, 'operator' => $operator];
    }

    /** ¿El segmento $id usa (directa o indirectamente) al segmento $target? */
    private function references(string $id, string $target, int $depth): bool
    {
        if ($id === $target) {
            return true;
        }
        if ($depth > 5) {
            return true; // cadenas demasiado largas se tratan como ciclo
        }
        $definition = Segment::query()->whereKey($id)->value('definition');
        $ast = is_string($definition) ? json_decode($definition, true) : $definition;
        foreach (self::segmentRefs(is_array($ast) ? $ast : []) as $ref) {
            $refId = PrefixedId::decode(Segment::ID_PREFIX, $ref);
            if ($refId !== null && $this->references($refId, $target, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * IDs públicos de los segmentos que usa un AST.
     *
     * @param  array<mixed>  $node
     * @return list<string>
     */
    public static function segmentRefs(array $node): array
    {
        $out = [];
        if (($node['type'] ?? null) === 'segment' && is_string($node['segment_id'] ?? null)) {
            $out[] = $node['segment_id'];
        }
        foreach (is_array($node['conditions'] ?? null) ? $node['conditions'] : [] as $child) {
            if (is_array($child)) {
                array_push($out, ...self::segmentRefs($child));
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $c
     * @return array{operator: string, value?: int}
     */
    private function countOperator(array $c, string $path): array
    {
        $op = $c['operator'] ?? 'ever';
        if (! in_array($op, self::COUNT_OPS, true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido.'));

            return ['operator' => 'ever'];
        }
        if (in_array($op, ['ever', 'never'], true)) {
            return ['operator' => $op];
        }
        $value = $c['value'] ?? null;
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            $this->fail($this->join($path, 'value'), __('Escribe un número de veces.'));

            return ['operator' => $op, 'value' => 1];
        }
        $value = (int) $value;
        if ($value < 0 || $value > 100000) {
            $this->fail($this->join($path, 'value'), __('El número de veces debe estar entre 0 y 100.000.'));
        }

        return ['operator' => $op, 'value' => $value];
    }

    /**
     * @param  array<mixed>  $c
     * @param  list<string>|null  $values  valores permitidos (enum)
     * @return array<string, mixed>
     */
    private function operatorValue(array $c, string $path, string $type, ?array $values): array
    {
        $op = $c['operator'] ?? null;
        if (! is_string($op) || ! in_array($op, Fields::operatorsFor($type), true)) {
            $this->fail($this->join($path, 'operator'), __('Operador inválido para este campo.'));

            return ['operator' => 'is_set'];
        }
        $vp = $this->join($path, 'value');
        $value = $c['value'] ?? null;

        switch ($op) {
            case 'is_set': case 'is_not_set': case 'this_month': case 'is_true': case 'is_false':
                return ['operator' => $op];
            case 'in': case 'not_in': case 'contains_any': case 'contains_all': case 'not_contains':
                if (! is_array($value) || $value === [] || count($value) > 500) {
                    $this->fail($vp, __('Elige al menos un valor.'));

                    return ['operator' => $op, 'value' => []];
                }
                $list = array_values(array_map(fn ($v) => mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, 200), $value));
                if ($values !== null && array_diff($list, $values) !== []) {
                    $this->fail($vp, __('Hay valores que no son válidos para este campo.'));
                }

                return ['operator' => $op, 'value' => $list];
            case 'between':
                if (! is_array($value) || count($value) !== 2) {
                    $this->fail($vp, __('Escribe el valor inicial y el final.'));

                    return ['operator' => $op, 'value' => [0, 0]];
                }
                $a = $type === 'date' ? $this->date($value[0], $vp) : $this->number($value[0], $vp);
                $b = $type === 'date' ? $this->date($value[1], $vp) : $this->number($value[1], $vp);
                if ($a !== null && $b !== null && $a > $b) {
                    $this->fail($vp, __('El valor inicial debe ser menor que el final.'));
                }

                return ['operator' => $op, 'value' => [$a, $b]];
            case 'before': case 'after':
                return ['operator' => $op, 'value' => $this->date($value, $vp)];
            case 'within_last_days': case 'more_than_days_ago': case 'within_next_days':
                $days = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
                if ($days < 1 || $days > 3650) {
                    $this->fail($vp, __('Escribe un número de días entre 1 y 3.650.'));
                }

                return ['operator' => $op, 'value' => $days];
            case 'gt': case 'gte': case 'lt': case 'lte':
                return ['operator' => $op, 'value' => $this->number($value, $vp)];
            default: // eq, neq, contains, starts_with
                if ($type === 'number') {
                    return ['operator' => $op, 'value' => $this->number($value, $vp)];
                }
                if (! is_scalar($value) || trim((string) $value) === '') {
                    $this->fail($vp, __('Escribe un valor.'));

                    return ['operator' => $op, 'value' => ''];
                }
                $string = mb_substr(trim((string) $value), 0, 200);
                if ($values !== null && in_array($op, ['eq', 'neq'], true) && ! in_array($string, $values, true)) {
                    $this->fail($vp, __('El valor no es válido para este campo.'));
                }

                return ['operator' => $op, 'value' => $string];
        }
    }

    private function number(mixed $value, string $path): ?float
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        $this->fail($path, __('Escribe un número.'));

        return null;
    }

    private function date(mixed $value, string $path): ?string
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return $value;
        }
        $this->fail($path, __('Escribe una fecha válida (AAAA-MM-DD).'));

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function window(mixed $w, string $path): array
    {
        if (! is_array($w)) {
            $this->fail($path, __('Ventana de tiempo inválida.'));

            return ['kind' => 'ever'];
        }

        return match ($w['kind'] ?? null) {
            'ever' => ['kind' => 'ever'],
            'this_month' => ['kind' => 'this_month'],
            'last_days' => (function () use ($w, $path): array {
                $days = $w['days'] ?? null;
                if (! (is_int($days) || (is_string($days) && ctype_digit($days))) || (int) $days < 1 || (int) $days > 3650) {
                    $this->fail($this->join($path, 'days'), __('Escribe un número de días entre 1 y 3.650.'));

                    return ['kind' => 'last_days', 'days' => 30];
                }

                return ['kind' => 'last_days', 'days' => (int) $days];
            })(),
            'between' => (function () use ($w, $path): array {
                $from = $this->date($w['from'] ?? null, $this->join($path, 'from'));
                $to = $this->date($w['to'] ?? null, $this->join($path, 'to'));
                if ($from !== null && $to !== null && $from > $to) {
                    $this->fail($path, __('La fecha inicial debe ser anterior a la final.'));
                }

                return ['kind' => 'between', 'from' => $from, 'to' => $to];
            })(),
            default => (function () use ($path): array {
                $this->fail($path, __('Ventana de tiempo inválida.'));

                return ['kind' => 'ever'];
            })(),
        };
    }

    private function fail(string $path, string $message): void
    {
        $this->errors[$path] ??= $message;
    }

    private function join(string $path, string $suffix): string
    {
        return $path === '' ? $suffix : $path.'.'.$suffix;
    }
}
