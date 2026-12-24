<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Support\OrderStatusWords;
use App\Domain\Contacts\Models\Contact;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué va a Base de cada contacto, lead o pedido (0.64.0): los valores de Growth con la forma de su clase
 * (`GrowthFields`), leídos por lotes (una consulta por tabla relacionada, nunca una por registro).
 *
 * `changed()` es **la** lectura de lo que cambió desde el cursor de una sincronización, con sus filtros (contactos con
 * correo o WhatsApp y sin fusionar, el grupo elegido, el embudo elegido, solo pedidos pagados).
 */
final class RecordValues
{
    /**
     * Los siguientes registros que cambiaron después de `(cursor_at, cursor_id)` y hasta `$until`, en orden.
     *
     * @return Collection<int, object{id: string, updated_at: string}>
     */
    public static function changed(BaseSync $sync, CarbonInterface $until, int $limit): Collection
    {
        $column = 't.'.self::changeColumn($sync->source);
        $alias = $sync->source === BaseSync::ORDERS ? DB::raw('t.projected_at as updated_at') : 't.updated_at';
        $query = self::base($sync)->select(['t.id', $alias])->whereNotNull($column)->where($column, '<=', $until);
        if ($sync->cursor_at !== null) {
            $at = $sync->cursor_at->format('Y-m-d H:i:s.v');
            $query->where(fn (Builder $q) => $q->where($column, '>', $at)
                ->orWhere(fn (Builder $w) => $w->where($column, '=', $at)->where('t.id', '>', (string) $sync->cursor_id)));
        }

        /** @var Collection<int, object{id: string, updated_at: string}> */
        return $query->orderBy($column)->orderBy('t.id')->limit($limit)->get();
    }

    /**
     * La columna que dice cuándo cambió algo en Growth. En los pedidos `updated_at` es la fecha de la tienda (un pedido
     * que llega tarde o una importación traen una fecha vieja, anterior al cursor); `projected_at` es cuándo lo escribió
     * el hub, y la tocan también la fusión, el borrado de datos y la confirmación de pago en el chat.
     */
    public static function changeColumn(string $source): string
    {
        return $source === BaseSync::ORDERS ? 'projected_at' : 'updated_at';
    }

    /**
     * Los IDs (de esta lista) que pasan los filtros de la sincronización.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function eligible(BaseSync $sync, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(self::base($sync)->whereIn('t.id', $ids)->pluck('t.id')->map(fn ($id) => (string) $id)->all());
    }

    /** Cuántos registros entran en la sincronización (para la pantalla). */
    public static function total(BaseSync $sync): int
    {
        return self::base($sync)->count();
    }

    /**
     * Los valores de Growth de cada registro, solo de las claves pedidas.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $keys
     * @return array<string, array<string, mixed>>
     */
    public static function build(BaseSync $sync, Workspace $workspace, array $ids, array $keys): array
    {
        if ($ids === []) {
            return [];
        }

        return match ($sync->source) {
            BaseSync::CONTACTS => self::contacts($workspace, $ids, array_flip($keys)),
            BaseSync::LEADS => self::leads($sync, $workspace, $ids, array_flip($keys)),
            default => self::orders($sync, $workspace, $ids, array_flip($keys)),
        };
    }

    public static function contactUrl(Workspace $workspace, string $contactId): string
    {
        return rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/contactos/ct_'.$contactId;
    }

    private static function base(BaseSync $sync): Builder
    {
        $wsId = $sync->workspace_id;

        return match ($sync->source) {
            BaseSync::CONTACTS => DB::table('contacts as t')->where('t.workspace_id', $wsId)->whereNull('t.merged_into_id')->whereNull('t.deleted_at')
                ->where(fn (Builder $q) => $q->whereNotNull('t.email_bidx')->orWhereNotNull('t.phone_bidx'))
                ->when(is_string($sync->option('segment_id')), fn (Builder $q) => $q->whereExists(fn (Builder $e) => $e->from('segment_memberships as sm')
                    ->whereColumn('sm.contact_id', 't.id')->where('sm.workspace_id', $wsId)->where('sm.segment_id', (string) $sync->option('segment_id')))),
            BaseSync::LEADS => DB::table('leads as t')->where('t.workspace_id', $wsId)
                ->when(is_string($sync->option('pipeline_id')), fn (Builder $q) => $q->where('t.pipeline_id', (string) $sync->option('pipeline_id'))),
            default => DB::table('orders as t')->where('t.workspace_id', $wsId)
                ->when((bool) $sync->option('only_paid'), fn (Builder $q) => $q->where('t.is_paid', true)),
        };
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, int>  $want
     * @return array<string, array<string, mixed>>
     */
    private static function contacts(Workspace $workspace, array $ids, array $want): array
    {
        $contacts = Contact::query()->whereIn('id', $ids)->get();
        $consents = self::consents($workspace, $ids, $want);
        $out = [];
        foreach ($contacts as $c) {
            $values = [
                'growth_id' => 'ct_'.$c->id,
                'name' => $c->displayName() !== '' ? $c->displayName() : null,
                'first_name' => $c->first_name,
                'last_name' => $c->last_name,
                'email' => $c->email,
                'phone' => $c->phone,
                'city' => $c->city,
                'country' => $c->country,
                'birthday' => ($b = $c->getAttribute('birthday')) instanceof CarbonInterface ? $b->format('Y-m-d') : null,
                'lifecycle' => self::word('lifecycle', $c->lifecycle_stage),
                'orders_count' => (int) $c->orders_count,
                'revenue' => $c->revenue_total_ws,
                'aov' => $c->aov_ws,
                'first_order_at' => $c->first_order_at,
                'last_order_at' => $c->last_order_at,
                'rfm' => self::word('rfm', $c->rfm_segment instanceof \BackedEnum ? (string) $c->rfm_segment->value : $c->rfm_segment),
                'churn' => self::word('churn', $c->churn_band),
                'clv' => $c->predicted_clv_12m_ws,
                'lead_score' => $c->lead_score,
                'points' => $c->points_balance,
                'tags' => array_values(array_filter(array_map('strval', (array) $c->tags))),
                'source' => self::channel($c->first_source['channel'] ?? null),
                'accepts_whatsapp' => isset($consents[$c->id]['whatsapp']),
                'accepts_email' => isset($consents[$c->id]['email']),
                'created_at' => $c->created_at,
                'url' => self::contactUrl($workspace, $c->id),
            ];
            foreach ($want as $key => $_) {
                if (str_starts_with($key, GrowthFields::CUSTOM_PREFIX)) {
                    $values[$key] = $c->custom_attributes[substr($key, strlen(GrowthFields::CUSTOM_PREFIX))] ?? null;
                }
            }
            $out[$c->id] = array_intersect_key($values, $want);
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, int>  $want
     * @return array<string, array<string, mixed>>
     */
    private static function leads(BaseSync $sync, Workspace $workspace, array $ids, array $want): array
    {
        $leads = Lead::query()->whereIn('id', $ids)->get();
        $contactIds = array_values(array_map(fn ($id) => (string) $id, $leads->pluck('contact_id')->filter()->unique()->all()));
        $contacts = isset($want['name']) || isset($want['email']) || isset($want['phone'])
            ? Contact::query()->whereIn('id', $contactIds)->get()->keyBy('id') : collect();
        $links = isset($want['contact']) ? self::contactLinks($sync, $contactIds) : [];
        $pipelines = LeadPipeline::query()->get()->keyBy('id');
        $reasons = isset($want['lost_reason']) ? LostReasons::for($workspace->id) : null;
        $owners = isset($want['owner']) ? User::query()->whereIn('id', $leads->pluck('owner_id')->filter()->unique()->values()->all())->pluck('name', 'id')->all() : [];
        $out = [];
        foreach ($leads as $l) {
            $pipeline = $pipelines->get($l->pipeline_id);
            $stage = $pipeline instanceof LeadPipeline ? $pipeline->stage((string) $l->stage) : null;
            $contact = $contacts->get($l->contact_id);
            $source = (array) $l->source;
            $values = [
                'growth_id' => 'ld_'.$l->id,
                'contact' => isset($links[$l->contact_id]) ? [$links[$l->contact_id]] : [],
                'name' => $contact instanceof Contact && $contact->displayName() !== '' ? $contact->displayName() : null,
                'email' => $contact instanceof Contact ? $contact->email : null,
                'phone' => $contact instanceof Contact ? $contact->phone : null,
                'stage' => is_array($stage) ? (string) ($stage['label'] ?? $l->stage) : $l->stage,
                'pipeline' => $pipeline instanceof LeadPipeline ? $pipeline->name : null,
                'service' => $l->service,
                'value' => $l->value_ws,
                'owner' => $owners[$l->owner_id] ?? null,
                'temperature' => self::word('temperature', $l->temperature),
                'score' => $l->score,
                'origin' => self::word('origin', $l->origin),
                'campaign' => is_string($source['utm_campaign'] ?? null) ? $source['utm_campaign'] : null,
                'gclid' => is_string($source['gclid'] ?? null) ? $source['gclid'] : null,
                'fbclid' => is_string($source['fbclid'] ?? null) ? $source['fbclid'] : null,
                'next_step' => $l->next_step,
                'next_step_at' => $l->next_step_at,
                'lost_reason' => $reasons?->text($l->lost_reason_key, $l->lost_reason),
                'won_at' => $l->won_at,
                'created_at' => $l->created_at,
                'url' => rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/leads?lead=ld_'.$l->id,
            ];
            $out[$l->id] = array_intersect_key($values, $want);
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, int>  $want
     * @return array<string, array<string, mixed>>
     */
    private static function orders(BaseSync $sync, Workspace $workspace, array $ids, array $want): array
    {
        $orders = Order::query()->whereIn('id', $ids)->get();
        $contactIds = array_values(array_map(fn ($id) => (string) $id, $orders->pluck('contact_id')->filter()->unique()->all()));
        $contacts = isset($want['name']) || isset($want['email']) || isset($want['phone'])
            ? Contact::query()->whereIn('id', $contactIds)->get()->keyBy('id') : collect();
        $links = isset($want['contact']) ? self::contactLinks($sync, $contactIds) : [];
        $items = isset($want['items']) ? self::items($workspace, $ids) : [];
        $status = OrderStatusWords::for($orders);
        $out = [];
        foreach ($orders as $o) {
            $contact = $contacts->get($o->contact_id);
            $values = [
                'growth_id' => 'ord_'.$o->id,
                'number' => $o->number !== null && $o->number !== '' ? (string) $o->number : (string) $o->external_id,
                'contact' => isset($links[$o->contact_id]) ? [$links[$o->contact_id]] : [],
                'name' => $contact instanceof Contact && $contact->displayName() !== '' ? $contact->displayName() : null,
                'email' => $contact instanceof Contact ? $contact->email : null,
                'phone' => $contact instanceof Contact ? $contact->phone : null,
                'status' => $status->of($o),
                'total' => $o->total,
                'subtotal' => $o->subtotal,
                'discount' => $o->discount,
                'shipping' => $o->shipping,
                'currency' => $o->currency,
                'paid' => (bool) $o->is_paid,
                'paid_at' => $o->paid_at,
                'payment_method' => $o->payment_method_title,
                'items' => $items[$o->id] ?? null,
                'items_count' => $o->items_count,
                'coupons' => implode(', ', array_map('strval', (array) $o->coupon_codes)) ?: null,
                'city' => $o->shipping_city,
                'created_at' => $o->created_at,
                'channel' => self::channel($o->channel_last ?? $o->channel_first),
                'attributed' => $o->attributed_message_id !== null || $o->attributed_flow_id !== null || $o->attributed_campaign_id !== null
                    || $o->attributed_referral_id !== null || $o->attributed_affiliate_id !== null || $o->attributed_widget_id !== null
                    || $o->attributed_banner_id !== null || $o->attributed_reco_kind !== null,
                'url' => $o->contact_id !== null ? self::contactUrl($workspace, (string) $o->contact_id) : null,
            ];
            $out[$o->id] = array_intersect_key($values, $want);
        }

        return $out;
    }

    /**
     * El registro de Base de cada contacto en la sincronización de contactos de este negocio (para el campo «Cliente»).
     *
     * @param  list<string>  $contactIds
     * @return array<string, int>
     */
    private static function contactLinks(BaseSync $sync, array $contactIds): array
    {
        $contactsSync = BaseSync::query()->where('source', BaseSync::CONTACTS)->value('id');
        if ($contactsSync === null || $contactIds === []) {
            return [];
        }

        return BaseRecord::query()->where('sync_id', $contactsSync)->whereIn('source_id', $contactIds)->whereNotNull('record_id')
            ->pluck('record_id', 'source_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * «2 × Camiseta azul» por línea, en el orden del pedido.
     *
     * @param  list<string>  $orderIds
     * @return array<string, string>
     */
    private static function items(Workspace $workspace, array $orderIds): array
    {
        $out = [];
        $rows = DB::table('order_items')->where('workspace_id', $workspace->id)->whereIn('order_id', $orderIds)
            ->orderBy('order_id')->orderBy('id')->get(['order_id', 'name', 'qty']);
        foreach ($rows as $row) {
            $qty = rtrim(rtrim(number_format((float) $row->qty, 2, '.', ''), '0'), '.');
            $line = $qty.' × '.trim((string) $row->name);
            $out[(string) $row->order_id] = isset($out[(string) $row->order_id]) ? $out[(string) $row->order_id]."\n".$line : $line;
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, int>  $want
     * @return array<string, array<string, true>>
     */
    private static function consents(Workspace $workspace, array $ids, array $want): array
    {
        if (! isset($want['accepts_whatsapp']) && ! isset($want['accepts_email'])) {
            return [];
        }
        $out = [];
        $rows = DB::table('contact_consents')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)
            ->where('purpose', 'marketing')->where('status', 'granted')->whereIn('channel', ['whatsapp', 'email'])->get(['contact_id', 'channel']);
        foreach ($rows as $row) {
            $out[(string) $row->contact_id][(string) $row->channel] = true;
        }

        return $out;
    }

    /** La palabra de un valor con su lista de `imagina_base.{grupo}` (o el valor tal cual si no está). */
    private static function word(string $group, mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $key = 'imagina_base.'.$group.'.'.$value;
        $word = __($key);

        return is_string($word) && $word !== $key ? $word : $value;
    }

    private static function channel(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $key = 'insight.channel.'.$value;
        $word = __($key);

        return is_string($word) && $word !== $key ? mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1) : $value;
    }
}
