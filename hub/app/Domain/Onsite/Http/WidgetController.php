<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Http;

use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Commerce\Support\CouponStore;
use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Queries\WebChatStats;
use App\Domain\Messaging\WebChat\Verify\CheckSetup;
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Onsite\Actions\ChangeWidgetStatus;
use App\Domain\Onsite\Actions\CreateWidget;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Queries\WidgetStats;
use App\Domain\Onsite\Support\LauncherStyle;
use App\Domain\Onsite\Support\WidgetImages;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Onsite\Support\WidgetSites;
use App\Domain\Onsite\Support\WidgetTemplates;
use App\Domain\Onsite\Support\WidgetValidator;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Csv;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API de «En el sitio» (modulos.md M12) para la SPA. Ver: viewDashboards; crear,
 * editar, activar, pausar, archivar o borrar: manageMarketing (queda en la auditoría).
 */
final class WidgetController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET onsite/widgets?status=&days=30 */
    public function index(Request $request, WidgetStats $stats): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $status = $request->query('status');
        $widgets = OnsiteWidget::query()
            ->when(is_string($status) && $status !== '', fn ($q) => $q->where('status', $status), fn ($q) => $q->where('status', '!=', 'archived'))
            ->orderByRaw("FIELD(status, 'active', 'paused', 'draft', 'archived')")->orderBy('priority')->orderByDesc('updated_at')
            ->limit(300)->get();
        [$from, $to] = $this->range($request);
        $summary = $stats->summary($this->current->get(), array_values($widgets->pluck('id')->map(fn ($id) => (string) $id)->all()), $from, $to);

        return response()->json([
            'data' => $widgets->map(fn (OnsiteWidget $w) => WidgetPresenter::make($w) + ['stats' => $summary[$w->id] ?? null])->values(),
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
        ]);
    }

    /** GET onsite/options: lo que necesita el constructor. */
    public function options(ConsentTexts $texts, CheckSetup $check): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $ws = $this->current->get();
        $sites = Site::query()->listed()->orderBy('created_at')->get()
            ->map(fn (Site $s) => ['id' => $s->publicId(), 'name' => (string) ($s->getAttribute('name') ?: $s->getAttribute('host')), 'url' => $s->getAttribute('url'), 'status' => $s->getAttribute('status'),
                'can' => SiteCapabilities::of($s), 'coupons' => CouponStore::for($s) !== null])->values();
        $segments = Segment::query()->orderBy('is_system')->orderBy('name')->get()
            ->map(fn (Segment $s) => ['id' => $s->publicId(), 'name' => $s->name, 'member_count' => $s->member_count])->values();
        $templates = DB::table('templates')->where('workspace_id', $ws->id)->whereNull('campaign_id')->where('channel', 'email')->where('status', '!=', 'archived')
            ->orderBy('name')->get(['id', 'name'])->map(fn ($t) => ['id' => 'tpl_'.$t->id, 'name' => (string) $t->name])->values();
        $categories = DB::table('product_categories')->where('workspace_id', $ws->id)->whereNull('deleted_at')
            ->orderBy('name')->limit(500)->get(['external_id', 'name'])->map(fn ($c) => ['id' => (string) $c->external_id, 'name' => (string) $c->name])->values();
        $brands = DB::table('products')->where('workspace_id', $ws->id)->whereNotNull('brand')->where('brand', '!=', '')
            ->distinct()->orderBy('brand')->limit(200)->pluck('brand')->values();
        // Las que tienen nuestro plugin: a una con la línea de código (0.95.0) nadie le pide actualizarlo, lo suyo lo sirve el hub al día.
        $connected = Site::query()->whereCan(SiteCapabilities::COMMANDS)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->get();

        return response()->json([
            'kinds' => OnsiteWidget::KINDS,
            // Dónde puede salir cada tipo (0.95.0, `WidgetSites`): lo que necesita, contra lo que puede cada web (`sites.can`, y `sites.coupons` si promete
            // un cupón); y si el negocio tiene dónde crear cupones, para no ofrecerle las plantillas que los dan.
            'needs' => WidgetSites::NEEDS,
            'coupons' => ! CouponStore::missing((string) $ws->id),
            'page_types' => WidgetSchema::PAGE_TYPES,
            'devices' => WidgetSchema::DEVICES,
            'triggers' => WidgetSchema::TRIGGERS,
            'templates' => WidgetTemplates::catalog(),
            'sites' => $sites,
            'segments' => $segments,
            'consent_texts' => $texts->current($ws),
            'email_templates' => $templates,
            'categories' => $categories,
            'brands' => $brands,
            'workspace' => ['currency' => $ws->currency, 'country' => $ws->country, 'timezone' => $ws->timezone],
            // Chat de la web (0.21.0): el paquete llega con el plugin 0.1.6; los sitios conectados con uno anterior no lo
            // muestran hasta actualizar (docs/diseno/chat-web.md §3.5). Desde la 0.26.0, el nombre con el que responde (la
            // vista previa), si hay un WhatsApp para «Seguir por WhatsApp» y los sitios que muestran el chat de antes
            // (plugin 0.1.6 o 0.1.7, §7.8).
            'web_chat' => [
                'agent_name' => WebChat::agentName($ws),
                'has_whatsapp' => WhatsAppNumber::digits($ws, WhatsAppNumber::account(null)) !== null,
                'min_plugin' => PluginRelease::WEB_CHAT_MIN,
                'outdated_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::WEB_CHAT_MIN)),
                'redesign_plugin' => PluginRelease::WEB_CHAT_REDESIGN,
                'old_chat_sites' => self::chatSites($connected, fn (?string $v) => ! PluginRelease::older($v, PluginRelease::WEB_CHAT_MIN)
                    && PluginRelease::older($v, PluginRelease::WEB_CHAT_REDESIGN)),
                // 0.32.0 (C9): los sitios con el chat rediseñado pero sin fotos ni PDF del negocio (reciben el enlace).
                'media_plugin' => PluginRelease::WEB_CHAT_MEDIA,
                'no_media_sites' => self::chatSites($connected, fn (?string $v) => ! PluginRelease::older($v, PluginRelease::WEB_CHAT_REDESIGN)
                    && PluginRelease::older($v, PluginRelease::WEB_CHAT_MEDIA)),
                // 0.59.0 (chat-web.md §8): los sitios que todavía no aplican el diseño a la medida (lo ven como antes).
                'style_plugin' => PluginRelease::WEB_CHAT_STYLE,
                'old_style_sites' => self::chatSites($connected, fn (?string $v) => ! PluginRelease::older($v, PluginRelease::WEB_CHAT_MEDIA)
                    && PluginRelease::older($v, PluginRelease::WEB_CHAT_STYLE)),
                'icons' => array_keys(LauncherStyle::ICONS),
                'icon_paths' => LauncherStyle::ICONS,
                'fonts' => LauncherStyle::FONTS,
                // 0.90.0 (chat-web.md §10): por dónde puede salir el código para comprobar quién es, y las webs que no muestran la tarjeta.
                'check' => $check->for($ws) + [
                    'plugin' => PluginRelease::WEB_CHAT_CHECK,
                    'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::WEB_CHAT_CHECK)),
                ],
            ],
            // Widgets de la tienda (0.26.1): con un plugin anterior al 0.1.9 el clic en un elemento no abre nada, la barra
            // de arriba tapa el encabezado y la ruleta no usa el color de la marca.
            // «Llamar por WhatsApp» (0.36.0): la opción del botón flotante y del chat solo con un número con las llamadas
            // activas; los sitios con un plugin anterior al 0.1.13 no la muestran hasta actualizar.
            'calls' => [
                'available' => CallingAccount::anyEnabled($ws->id),
                'plugin' => PluginRelease::WA_CALLS,
                'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::WA_CALLS)),
            ],
            'store_widgets' => [
                'plugin' => PluginRelease::STORE_WIDGETS,
                'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::STORE_WIDGETS)),
            ],
            // Conversión en la tienda (0.55.0): la barra de envío gratis, «sale hoy» o la cuenta regresiva, el botón de
            // compra fijo, los sugeridos al agregar al carrito y la popularidad necesitan el plugin 0.1.18; con uno anterior
            // no se publican.
            'conversion_widgets' => [
                'plugin' => PluginRelease::CONVERSION_WIDGETS,
                'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::CONVERSION_WIDGETS)),
            ],
            // Popup al nivel de Privy (0.30.0, W2 a W4): con un plugin anterior al 0.1.10 el popup no toma la marca ni la
            // hoja inferior en el celular, y no muestra «No, gracias», el vencimiento ni «Recíbelo por WhatsApp».
            'popup_widgets' => [
                'plugin' => PluginRelease::STORE_WIDGETS_V2,
                'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::STORE_WIDGETS_V2)),
            ],
            // Estilos de diseño (0.34.0, W11): con un plugin anterior al 0.1.12 el widget sale con la forma clásica (los
            // colores, la imagen y los textos sí llegan).
            'design_styles' => [
                'styles' => WidgetSchema::STYLES,
                'kinds' => WidgetSchema::STYLE_KINDS,
                'image_kinds' => WidgetSchema::IMAGE_KINDS,
                'plugin' => PluginRelease::STORE_WIDGETS_V3,
                'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::STORE_WIDGETS_V3)),
                // Ajustes finos (0.59.0): el tamaño, el fondo, la letra y el título centrado llegan con el plugin 0.1.21.
                'look_new' => WidgetSchema::LOOK_NEW,
                'look_plugin' => PluginRelease::WIDGET_LOOK,
                'look_old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::WIDGET_LOOK)),
            ],
            // Días y horas (0.59.0): el horario de atención guardado del negocio para la opción «En tu horario de atención».
            'business_hours' => BusinessHours::describe(BusinessHours::orDefault($ws)),
            // Botón de WhatsApp con contexto (0.30.0, W9): el horario que usa el saludo (null si no está guardado: va el de
            // fábrica), el color de la marca y los sitios con un plugin anterior al 0.1.10, que muestran el botón de antes.
            'wa_button' => [
                'hours' => BusinessHours::of($ws),
                'default_hours' => BusinessHours::DEFAULT,
                'brand_color' => BrandKit::color($ws),
                'whatsapp_color' => BrandKit::WHATSAPP_GREEN,
                'plugin' => PluginRelease::STORE_WIDGETS_V2,
                'old_sites' => self::chatSites($connected, fn (?string $v) => PluginRelease::older($v, PluginRelease::STORE_WIDGETS_V2)),
                // 0.59.0: la forma, el tamaño, la sombra, la animación y cuándo aparece llegan con el plugin 0.1.21.
                'style_plugin' => PluginRelease::WEB_CHAT_STYLE,
                'old_style_sites' => self::chatSites($connected, fn (?string $v) => ! PluginRelease::older($v, PluginRelease::STORE_WIDGETS_V2)
                    && PluginRelease::older($v, PluginRelease::WEB_CHAT_STYLE)),
            ],
        ]);
    }

    /** POST onsite/widgets {name, kind, site_id?} o {name, template, site_id?} (galería de plantillas, WidgetTemplates) */
    public function store(Request $request, CreateWidget $create): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'template' => ['nullable', 'string', Rule::in(array_keys(WidgetTemplates::ALL))],
            'kind' => ['required_without:template', 'nullable', Rule::in(OnsiteWidget::KINDS)],
            'site_id' => ['nullable', 'string'],
        ]);
        $template = is_string($data['template'] ?? null) ? $data['template'] : null;
        $kind = $template !== null ? (string) WidgetTemplates::kind($template) : (string) $data['kind'];
        $siteId = null;
        if (! empty($data['site_id'])) {
            $site = Site::findByPublicId((string) $data['site_id']);
            if ($site === null) {
                throw ValidationException::withMessages(['site_id' => __('El sitio no existe en este espacio de trabajo.')]);
            }
            $siteId = $site->id;
        }
        /** @var User $user */
        $user = $request->user();
        $overrides = match (true) {
            $template !== null => WidgetTemplates::overrides($template, $this->current->get()),
            CouponStore::missing($this->current->id()) => WidgetTemplates::withoutCoupon($kind),
            default => [],
        };
        $widget = $create->handle((string) $data['name'], $kind, $siteId, $user->id, $overrides);

        return response()->json(WidgetPresenter::make($widget->load('quiz'), true), 201);
    }

    /** GET onsite/widgets/{widget} */
    public function show(string $widget): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(WidgetPresenter::make($this->find($widget), true));
    }

    /** PATCH onsite/widgets/{widget}: name, site_id, priority, targeting, variants, consent_config, coupon_config, quiz, starts_at, ends_at, ab_auto_winner */
    public function update(Request $request, string $widget, WidgetValidator $validator): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($widget);
        if ($model->status === 'archived') {
            throw ValidationException::withMessages(['status' => __('El widget está archivado. Duplícalo para volver a usarlo.')]);
        }
        $attributes = $validator->validate($model, $request->all());
        $gave = WidgetSchema::givesCoupon($model);
        $quiz = $attributes['quiz'] ?? null;
        unset($attributes['quiz']);
        if ($request->has('ab_auto_winner')) {
            $attributes['stats'] = array_merge((array) ($model->stats ?? []), ['auto_winner' => $request->boolean('ab_auto_winner')]);
        }

        DB::transaction(function () use ($model, $attributes, $quiz, $validator, $gave): void {
            $model->forceFill($attributes)->save();
            if (is_array($quiz)) {
                Quiz::query()->updateOrCreate(['widget_id' => $model->id], $quiz);
                $model->load('quiz');
            }
            // Un widget activo no puede quedar incompleto en el sitio. Al que ya estaba con su cupón se le puede cambiar un texto (0.95.0).
            if ($model->status === 'active') {
                $validator->assertActivatable($model, ! $gave);
            }
        });
        $this->audit->handle('onsite_widget.updated', $model, ['fields' => array_keys($attributes)], $this->current->id());

        return response()->json(WidgetPresenter::make($model->refresh()->load('quiz'), true));
    }

    /** DELETE onsite/widgets/{widget}: solo sin capturas (si no, se archiva). */
    public function destroy(string $widget): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($widget);
        if (WidgetCapture::query()->where('widget_id', $model->id)->exists()) {
            return response()->json(['message' => __('Este widget ya capturó contactos: archívalo para conservar sus estadísticas.')], 409);
        }
        DB::transaction(function () use ($model): void {
            Quiz::query()->where('widget_id', $model->id)->delete();
            $model->delete();
        });
        $this->audit->handle('onsite_widget.deleted', $model, ['name' => $model->name], $this->current->id());

        return response()->json(['ok' => true]);
    }

    /** POST onsite/widgets/{widget}/duplicate */
    public function duplicate(Request $request, string $widget): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $source = $this->find($widget);
        /** @var User $user */
        $user = $request->user();
        $copy = DB::transaction(function () use ($source, $user): OnsiteWidget {
            $copy = $source->replicate(['status', 'stats', 'created_by']);
            $copy->forceFill([
                'name' => mb_substr(__(':name (copia)', ['name' => $source->name]), 0, 160),
                'status' => 'draft',
                'stats' => isset($source->stats['auto_winner']) ? ['auto_winner' => $source->stats['auto_winner']] : null,
                'created_by' => $user->id,
            ])->save();
            if ($source->quiz !== null) {
                Quiz::query()->create(['widget_id' => $copy->id, 'questions' => $source->quiz->questions, 'outcomes' => $source->quiz->outcomes]);
            }

            return $copy;
        });
        $this->audit->handle('onsite_widget.created', $copy, ['name' => $copy->name, 'kind' => $copy->kind, 'from' => $source->publicId()], $this->current->id());

        return response()->json(WidgetPresenter::make($copy->load('quiz'), true), 201);
    }

    /** POST onsite/widgets/{widget}/activate */
    public function activate(string $widget, ChangeWidgetStatus $status): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');

        return $this->transition($status, $this->find($widget), 'active');
    }

    /** POST onsite/widgets/{widget}/pause */
    public function pause(string $widget, ChangeWidgetStatus $status): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');

        return $this->transition($status, $this->find($widget), 'paused');
    }

    /** POST onsite/widgets/{widget}/archive */
    public function archive(string $widget, ChangeWidgetStatus $status): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');

        return $this->transition($status, $this->find($widget), 'archived');
    }

    /** GET onsite/widgets/{widget}/stats?days=30 | from=&to= */
    public function stats(Request $request, string $widget, WidgetStats $stats, WebChatStats $chat): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($widget);
        [$from, $to] = $this->range($request);
        if ($model->kind === 'web_chat') {
            // El chat no tiene vistas ni envíos que sirvan: sus resultados son los chats (chat-web.md §7.6).
            return response()->json(['chat' => $chat->detail($this->current->get(), $model, $from, $to), 'currency' => $this->current->get()->currency]);
        }

        return response()->json($stats->detail($this->current->get(), $model, $from, $to) + [
            'currency' => $this->current->get()->currency,
            'winner' => $model->stats['winner'] ?? null,
        ]);
    }

    /** GET onsite/widgets/{widget}/captures?cursor= — quiénes dejaron sus datos, de a 50 («Ver más», 0.81.0), sin datos de contacto para quien no puede verlos. */
    public function captures(string $widget): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($widget);
        $page = WidgetCapture::query()->where('widget_id', $model->id)->orderByDesc('captured_at')->orderByDesc('id')->cursorPaginate(50);
        $rows = $page->getCollection();
        $canSee = Gate::allows('ws.viewAllContacts');
        $contacts = $canSee ? Contact::query()->whereIn('id', $rows->pluck('contact_id')->all())->get()->keyBy('id') : collect();
        $coupons = self::coupons($this->current->id(), $rows);

        return response()->json(['next_cursor' => $page->nextCursor()?->encode(), 'data' => $rows->map(function (WidgetCapture $c) use ($contacts, $coupons, $canSee) {
            $contact = $contacts[$c->contact_id] ?? null;
            $name = $contact !== null ? trim((string) $contact->getAttribute('first_name').' '.(string) $contact->getAttribute('last_name')) : '';

            return [
                'contact' => $canSee ? [
                    'id' => PrefixedId::encode(Contact::ID_PREFIX, $c->contact_id),
                    'name' => $name !== '' ? $name : null,
                    'email' => $contact?->getAttribute('email') !== null ? Pii::maskEmail((string) $contact->getAttribute('email')) : null,
                ] : null,
                'variant' => $c->variant,
                'was_known' => $c->was_known,
                'coupon' => $coupons[$c->coupon_id ?? '']['code'] ?? null,
                'coupon_state' => $coupons[$c->coupon_id ?? '']['state'] ?? null,
                'prize' => $c->prize,
                'answers' => $c->answers,
                'captured_at' => $c->captured_at->toIso8601String(),
            ];
        })->values()]);
    }

    /**
     * GET onsite/widgets/{widget}/captures/export — todos los datos capturados en un CSV (0.81.0), con el mismo permiso y la
     * misma auditoría que la lista de contactos. Las respuestas del quiz van con sus preguntas.
     */
    public function exportCaptures(string $widget, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.exportContacts');
        $model = $this->find($widget);
        $query = WidgetCapture::query()->where('widget_id', $model->id);
        $audit->handle('onsite_widget.captures_exported', $model, ['name' => $model->name, 'count' => (clone $query)->count()], $this->current->id());
        // Se lee aquí: mientras se escribe el archivo ya no hay un espacio de trabajo activo.
        $workspaceId = $this->current->id();
        $tz = $this->current->get()->timezone ?: 'America/Bogota';
        $prizes = array_column((array) ($model->coupon_config['prizes'] ?? []), 'label', 'key');
        $questions = collect($model->quiz->questions ?? [])->keyBy('id');
        $answer = function (string $question, string $option) use ($questions): string {
            $q = $questions->get($question);

            return ($q['text'] ?? $question).': '.(array_column((array) ($q['options'] ?? []), 'label', 'key')[$option] ?? $option);
        };

        return response()->streamDownload(function () use ($query, $workspaceId, $tz, $prizes, $answer): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['fecha', 'nombre', 'apellido', 'correo', 'telefono', 'version', 'ya_era_contacto', 'cupon', 'premio', 'respuestas', 'id_contacto'], ',', '"', '');
            $query->chunkByIdDesc(500, function ($rows) use ($out, $workspaceId, $tz, $prizes, $answer): void {
                $people = Contact::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('id', $rows->pluck('contact_id')->all())->get()->keyBy('id');
                $coupons = self::coupons($workspaceId, $rows);
                foreach ($rows as $c) {
                    /** @var WidgetCapture $c */
                    $coupon = $coupons[$c->coupon_id ?? ''] ?? null;
                    $p = $people->get($c->contact_id);
                    fputcsv($out, Csv::row([
                        $c->captured_at->copy()->setTimezone($tz)->format('Y-m-d H:i'), $p->first_name ?? '', $p->last_name ?? '', $p->email ?? '', $p->phone ?? '',
                        strtoupper($c->variant ?? 'a'), (string) ($c->was_known ? __('sí') : __('no')), match ($coupon['state'] ?? null) {
                            'pending' => (string) __('(en camino)'), 'failed' => (string) __('(la tienda no lo pudo crear)'), default => (string) ($coupon['code'] ?? ''),
                        }, (string) ($prizes[$c->prize ?? ''] ?? $c->prize ?? ''),
                        implode(' | ', array_map(fn ($k, $v) => $answer((string) $k, (string) $v), array_keys($c->answers ?? []), array_values($c->answers ?? []))),
                        PrefixedId::encode(Contact::ID_PREFIX, $c->contact_id),
                    ]), ',', '"', '');
                }
            });
            fclose($out);
        }, 'capturas-'.(Str::slug($model->name) ?: 'widget').'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Los cupones de esas capturas. El que la tienda todavía está creando (`pending`) o no pudo crear (`failed`) va sin su
     * código: nadie lo puede usar (0.84.0).
     *
     * @param  iterable<int, WidgetCapture>  $rows
     * @return array<string, array{code: string|null, state: 'pending'|'failed'|null}>
     */
    private static function coupons(string $workspaceId, iterable $rows): array
    {
        $out = [];
        foreach (DB::table('coupons_issued')->where('workspace_id', $workspaceId)->whereIn('id', collect($rows)->pluck('coupon_id')->filter()->all())->get(['id', 'code', 'status']) as $c) {
            $state = match ($c->status) {
                'pending' => 'pending', 'failed' => 'failed', default => null
            };
            $out[(string) $c->id] = ['code' => $state === null ? (string) $c->code : null, 'state' => $state];
        }

        return $out;
    }

    /**
     * Los sitios conectados cuyo plugin cumple `$matches` (por su versión), como los lee el editor del chat.
     *
     * @param  Collection<int, Site>  $sites
     * @param  callable(?string): bool  $matches
     * @return list<array{id: string, name: string, plugin_version: string|null}>
     */
    private static function chatSites(Collection $sites, callable $matches): array
    {
        $out = [];
        foreach ($sites as $site) {
            $version = $site->getAttribute('plugin_version');
            $version = is_string($version) && $version !== '' ? $version : null;
            if ($matches($version)) {
                $out[] = ['id' => $site->publicId(), 'name' => (string) ($site->getAttribute('name') ?: $site->getAttribute('host')), 'plugin_version' => $version];
            }
        }

        return $out;
    }

    private function transition(ChangeWidgetStatus $status, OnsiteWidget $model, string $to): JsonResponse
    {
        $status->handle($model, $to);

        return response()->json(WidgetPresenter::make($model->load('quiz'), true));
    }

    /**
     * POST onsite/widgets/{widget}/images {file}: sube la imagen del popup o formulario (0.34.0, W11) y devuelve su URL
     * pública, que el editor pone en `design.image_url` de la variante (se guarda con el widget, como un enlace).
     */
    public function uploadImage(Request $request, string $widget, WidgetImages $images): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($widget);
        if (! in_array($model->kind, WidgetSchema::UPLOAD_KINDS, true)) {
            throw ValidationException::withMessages(['file' => __('Este tipo de widget no lleva imagen.')]);
        }
        $request->validate(['file' => ['required', 'file', 'max:'.(int) config('igr-capture.images.max_kb', 5120)]]);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => __('No pudimos leer la imagen.')]);
        }
        try {
            $url = $images->store($model, $file);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $this->audit->handle('onsite_widget.image_uploaded', $model, ['name' => $model->name], $this->current->id());

        return response()->json(['url' => $url], 201);
    }

    private function find(string $publicId): OnsiteWidget
    {
        $widget = OnsiteWidget::findByPublicId($publicId);
        abort_if($widget === null, 404);

        return $widget->load('quiz');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(Request $request): array
    {
        $tz = $this->current->get()->timezone ?: 'America/Bogota';
        try {
            if (is_string($request->query('from')) && is_string($request->query('to'))) {
                $from = CarbonImmutable::parse((string) $request->query('from'), $tz)->startOfDay();
                $to = CarbonImmutable::parse((string) $request->query('to'), $tz)->endOfDay();
                if ($to->greaterThan($from) && $from->diffInDays($to) <= 400) {
                    return [$from->utc(), $to->utc()];
                }
            }
        } catch (\Throwable) {
            // rango inválido: se usa el de por defecto
        }
        $days = max(1, min(365, (int) $request->query('days', '30')));
        $now = CarbonImmutable::now($tz);

        return [$now->subDays($days - 1)->startOfDay()->utc(), $now->endOfDay()->utc()];
    }
}
