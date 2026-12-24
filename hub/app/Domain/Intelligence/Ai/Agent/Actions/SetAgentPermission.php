<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPermissions;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\PermissionProblem;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * El permiso de una cosa que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5): **la** forma de cambiarlo, para una acción
 * del negocio (`action`) y para lo que ya sabía hacer (`own`, `OwnThings`). Vale en el momento y no toca lo demás: una acción no vuelve
 * a borrador y lo que estaba sin publicar sigue sin publicar.
 *
 * El cupón y los cobros se apagan donde siempre (`discount_rules`, `charges`), en lo publicado **y** en el borrador, y para cada agente
 * que tenga el suyo: así ninguna pantalla dice otra cosa. Queda quiénes daban el cupón para devolvérselo a ellos al prenderlo.
 *
 * Al pasar a «Le pregunta a tu equipo» o «Apagada», lo que esperaba el «Sí» de un cliente vence: ya no basta con él.
 *
 * Cotizar (0.92.0) sin que nadie del equipo la vea pide además hasta cuánto (`OwnThings::QUOTE_LIMIT`), en la moneda del negocio. Abrir un caso
 * (0.93.0) lleva cuándo (`OwnThings::CASE_WHEN`): volver al texto de siempre lo borra, para que siga al idioma y a las mejoras de la app.
 */
final class SetAgentPermission
{
    /** En `ai_agent_settings.permissions`: los agentes que daban el cupón cuando se apagó. */
    private const COUPON_FROM = 'coupon_from';

    public function __construct(
        private readonly ActionRunners $runners,
        private readonly AgentPermissions $list,
        private readonly AgentConfig $config,
        private readonly PackageCatalog $packages,
        private readonly RecordAuditLog $audit,
    ) {}

    /** ¿Ya leyó qué significa «La usa sola» en algo que cambia algo? Se explica una vez por persona y por negocio. */
    public static function understood(string $workspaceId, string $userId): bool
    {
        return DB::table('onboarding_user_states')->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereNotNull('alone_understood_at')->exists();
    }

    /**
     * Una acción del negocio. Prenderla exige lo de siempre: que la prueba de como está ahora haya salido bien.
     *
     * @throws PermissionProblem
     */
    public function action(AgentAction $action, string $mode, string $userId, bool $understood = false): AgentAction
    {
        return DB::transaction(function () use ($action, $mode, $userId, $understood): AgentAction {
            $row = AgentAction::query()->where('workspace_id', $action->workspace_id)->lockForUpdate()->findOrFail($action->id);
            $before = $row->mode();
            if ($mode === $before || ($mode === OwnThings::OFF && $row->status !== 'active')) {
                return $row;
            }
            if ($mode !== OwnThings::OFF) {
                if ($mode === 'customer' && $row->kind === 'read' && $row->permission !== 'customer') {
                    throw new PermissionProblem('read_only', __('Esta acción solo consulta: no hay nada que el cliente tenga que confirmar.'));
                }
                $runner = $this->runners->for($row);
                if ($runner === null || ($runner->mustBeTested($row) && ! $row->testedCurrent())) {
                    throw new PermissionProblem('untested', __('Prueba la acción como está ahora y, si sale bien, préndela.'));
                }
                if ($mode === 'alone' && $row->kind !== 'read') {
                    $this->alone($row->workspace_id, $userId, $understood);
                }
            }
            $row->fill(($mode === OwnThings::OFF ? ['status' => 'paused'] : ['status' => 'active', 'permission' => $mode]) + ['updated_by' => $userId]);
            if ($row->isDirty('status')) {
                // Lo decidió una persona: las fallas de antes ya no cuentan (0.87.0).
                $row->forceFill(ActionHealth::CLEAN);
            }
            $row->save();
            if (in_array($mode, ['team', OwnThings::OFF], true)) {
                SaveAgentAction::expirePending($row);
            }
            if ($row->type === 'mcp' && $row->wasChanged('status')) {
                LooseTools::forget($row->workspace_id);
            }
            $this->audit->handle('agent.permission_changed', $row, ['before' => ['permission' => $before], 'after' => ['permission' => $row->mode()]], $row->workspace_id, null, $userId);

            return $row;
        });
    }

    /**
     * Algo que el agente ya sabía hacer.
     *
     * @param  string|null  $limit  solo al cotizar: hasta cuánto la manda sin que el equipo la vea; null deja el que tenía
     * @param  string|null  $when  solo al abrir casos: cuándo lo hace; null deja lo que tenía y vacío vuelve a lo de siempre
     *
     * @throws PermissionProblem
     */
    public function own(Workspace $workspace, string $key, string $mode, string $userId, bool $understood = false, ?string $limit = null, ?string $when = null): void
    {
        DB::transaction(function () use ($workspace, $key, $mode, $userId, $understood, $limit, $when): void {
            $settings = AgentSettings::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first() ?? AgentSettings::current($workspace->id);
            $row = collect($this->list->rows($workspace))->firstWhere('key', $key);
            if ($row === null) {
                throw new PermissionProblem('setup', match ($key) {
                    OwnThings::COUPON => __('Conecta tu tienda en Conexiones para que tu agente dé cupones.'),
                    default => __('Crea un servicio en Agenda para que tu agente maneje citas.'),
                });
            }
            // Lo que muestra la pantalla: si algo está sin publicar, cómo queda al publicar.
            [$today, $shown] = [(string) $row['mode'], (string) ($row['next'] ?? $row['mode'])];
            $currency = AgentPermissions::currency($workspace);
            $had = $key === OwnThings::QUOTE ? OwnThings::quoteLimit($settings, $currency) : null;
            $upTo = $key === OwnThings::QUOTE && $limit !== null ? Decimal::of($limit) : $had;
            $hadWhen = OwnThings::caseWhen($settings);
            $newWhen = $key === OwnThings::OPEN_CASE && $when !== null ? (trim($when) !== '' ? trim($when) : OwnThings::caseWhenDefault()) : $hadWhen;
            if ($mode === $shown && $mode === $today && $upTo === $had && $newWhen === $hadWhen) {
                return;
            }
            if ($mode !== OwnThings::OFF) {
                if ($row['needs'] === 'skill') {
                    throw new PermissionProblem('skill', match ($key) {
                        OwnThings::COUPON => __('Tu agente no arma carritos. Prende «Armar carritos y enlaces de pago» en Agente → Cómo atiende → Habilidades.'),
                        OwnThings::QUOTE => __('Tu agente no cotiza. Prende «Cotizar» en Agente → Cómo atiende → Habilidades.'),
                        default => __('Tu agente no maneja la agenda. Prende «Agendar, mover y cancelar citas» en Agente → Cómo atiende → Habilidades.'),
                    });
                }
                if ($row['needs'] === 'setup') {
                    throw new PermissionProblem('setup', $key === OwnThings::COUPON ? __('Escribe el cupón y cómo lo ofrece en Agente → Cómo atiende → Habilidades, en «Descuentos».')
                        : __('Escribe qué puede cobrar y cuánto en Agente → Cómo atiende → Cobros.'));
                }
                if ($key === OwnThings::QUOTE && $mode !== 'team' && $upTo === null) {
                    throw new PermissionProblem('limit', __('Escribe hasta cuánto puede cotizar sin que tu equipo la vea.'));
                }
                if ($mode === 'alone' && $today !== 'alone') {
                    $this->alone($workspace->id, $userId, $understood);
                }
            }
            $photo = AgentConfig::snapshot($workspace->id);
            $permissions = (array) ($settings->permissions ?? []);
            if ($mode !== OwnThings::OFF || ! in_array($key, [OwnThings::COUPON, OwnThings::CHARGE], true)) {
                $permissions[$key] = $mode;
            }
            if ($upTo !== $had) {
                $permissions[OwnThings::QUOTE_LIMIT] = ['amount' => $upTo, 'currency' => $currency];
            }
            if ($newWhen !== $hadWhen) {
                $permissions[OwnThings::CASE_WHEN] = $newWhen !== OwnThings::caseWhenDefault() ? $newWhen : null;
            }
            match ($key) {
                OwnThings::COUPON => $permissions[self::COUPON_FROM] = $this->coupons($settings, $mode !== OwnThings::OFF, (array) ($permissions[self::COUPON_FROM] ?? []), $userId),
                OwnThings::CHARGE => $this->charges($workspace, $settings, $mode !== OwnThings::OFF),
                default => null,
            };
            $settings->permissions = array_filter($permissions, fn (mixed $v): bool => $v !== [] && $v !== null);
            AgentConfig::prune($settings);
            $settings->save();
            $this->config->switched($workspace, $photo, $userId);
            if (in_array($mode, ['team', OwnThings::OFF], true)) {
                self::expire($workspace->id, $key);
            }
            $limits = fn (?string $v): array => $upTo !== $had ? ['limit' => $v !== null ? OrderActions::money($v, $currency) : null] : [];
            $whens = fn (string $v): array => $newWhen !== $hadWhen ? ['case_when' => $v] : [];
            $this->audit->handle('agent.permission_changed', null, ['what' => OwnThings::name($key), 'before' => ['permission' => $shown] + $limits($had) + $whens($hadWhen), 'after' => ['permission' => $mode] + $limits($upTo) + $whens($newWhen)],
                $workspace->id, null, $userId);
        });
    }

    /** La primera vez, nadie deja que el agente cambie algo por su cuenta sin haber leído lo que significa. */
    private function alone(string $workspaceId, string $userId, bool $understood): void
    {
        if (self::understood($workspaceId, $userId)) {
            return;
        }
        if (! $understood) {
            throw new PermissionProblem('alone_needs_ok', __('Si la usa sola, tu agente lo hace en el momento, sin preguntarle a nadie. Confirma que lo quieres así.'));
        }
        $now = Carbon::now();
        DB::table('onboarding_user_states')->upsert([['workspace_id' => $workspaceId, 'user_id' => $userId, 'alone_understood_at' => $now, 'created_at' => $now, 'updated_at' => $now]],
            ['workspace_id', 'user_id'], ['alone_understood_at', 'updated_at']);
    }

    /**
     * Prende o apaga el descuento donde vive: el del principal y el de cada agente que tenga el suyo, publicado y en borrador.
     *
     * @param  array<array-key, mixed>  $from  a quiénes se lo quitaron la última vez
     * @return list<string> a quiénes se les quitó ahora, para devolvérselo a ellos; vacío al prenderlo
     */
    private function coupons(AgentSettings $settings, bool $on, array $from, string $userId): array
    {
        $agents = AgentProfile::query()->where('workspace_id', $settings->workspace_id)->lockForUpdate()->get();
        // Cada quien con sus dos copias: lo publicado y lo que está sin publicar.
        $own = [AgentProfile::MAIN => [(array) ($settings->discount_rules ?? []), AgentConfig::draftFields($settings)['discount_rules'] ?? null]];
        foreach ($agents as $a) {
            $own[$a->key] = [(array) ($a->published['discount_rules'] ?? []), $a->discount_rules];
        }
        $can = fn (mixed $rules): bool => is_array($rules) && AgentPermissions::ready((new AgentSettings)->forceFill(['discount_rules' => $rules]), OwnThings::COUPON, false);
        if ($on) {
            $able = array_keys(array_filter($own, fn (array $copies): bool => $can($copies[0]) || $can($copies[1])));
            $who = array_values(array_intersect($able, array_map('strval', $from)));
            $who = $who !== [] ? $who : (in_array(AgentProfile::MAIN, $able, true) ? [AgentProfile::MAIN] : $able);
        } else {
            $who = array_keys(array_filter($own, fn (array $copies): bool => OwnThings::hasDiscount($copies[0]) || (is_array($copies[1]) && OwnThings::hasDiscount($copies[1]))));
        }
        $set = fn (mixed $rules): mixed => is_array($rules) && $rules !== [] && (! $on || $can($rules)) ? ['enabled' => $on] + $rules : $rules;
        if (in_array(AgentProfile::MAIN, $who, true)) {
            $settings->discount_rules = $set($settings->discount_rules);
            self::draft($settings, 'discount_rules', $set);
        }
        foreach ($agents as $a) {
            if (in_array($a->key, $who, true)) {
                $published = $a->published;
                if (is_array($published)) {
                    $published['discount_rules'] = $set($published['discount_rules'] ?? null);
                }
                $a->forceFill(['discount_rules' => $set($a->discount_rules), 'published' => $published, 'updated_by' => $userId])->save();
            }
        }

        return $on ? [] : array_values(array_map('strval', $who));
    }

    /** Los cobros de la IA, publicados y en borrador. Se prenden donde haya algo que cobrar, en la moneda de la cuenta. */
    private function charges(Workspace $workspace, AgentSettings $settings, bool $on): void
    {
        $packages = $this->packages->offered($workspace, 'chat') !== [];
        $set = function (mixed $rules) use ($on, $packages, $workspace): mixed {
            $charges = (new AgentSettings)->forceFill(['charges' => $rules])->chargeRules();
            if ($charges['enabled'] === $on || ($on && $charges['items'] === [] && ! $packages)) {
                return $rules;
            }

            return ['enabled' => $on, 'currency' => $charges['currency'] ?? PaymentAccount::preferred()->currency ?? $workspace->currency] + $charges;
        };
        $settings->charges = $set($settings->getAttribute('charges'));
        self::draft($settings, 'charges', $set);
    }

    /** Lo mismo en lo que está sin publicar, si ese grupo tiene cambios esperando. */
    private static function draft(AgentSettings $settings, string $field, callable $set): void
    {
        $draft = $settings->getAttribute('draft');
        if (is_array($draft) && is_array($draft['settings'][$field] ?? null)) {
            $draft['settings'][$field] = $set($draft['settings'][$field]);
            $settings->setAttribute('draft', $draft);
        }
    }

    /** Lo que esperaba el «Sí» del cliente ya no se hace: ahora lo autoriza el equipo, o está apagada. */
    private static function expire(string $workspaceId, string $key): void
    {
        $keys = array_map(fn (string $k): string => OwnThings::action($k, 'customer')->key, $key === OwnThings::CHARGE ? [OwnThings::CHARGE, OwnThings::PACKAGE] : [$key]);
        AgentActionRun::query()->where('workspace_id', $workspaceId)->whereIn('action_key', $keys)->where('status', 'awaiting_confirmation')
            ->update(['status' => 'expired', 'updated_at' => Carbon::now()]);
    }
}
