<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * En qué va el WhatsApp propio de cada fecha comercial grande (0.85.0, M22): la plantilla `wa_date_*` de la biblioteca, que nombra la
 * fecha. La prepara una persona (`PrepareCalendarWhatsApp`), Meta la revisa una sola vez y sirve todos los años; mientras no esté
 * aprobada, la campaña sale con la de su objetivo (`CalendarChannel::apply`).
 *
 * - `missing`: no está en la cuenta de Meta de ninguno de sus números (nunca se envió, o quedó en la de uno que ya no está).
 * - `review`, `approved` y `rejected`, con el motivo.
 * - `paused`: Meta la pausó, la desactivó o la archivó porque pasó mucho tiempo sin usarse.
 *
 * Lo lee una sola vez para todas las fechas, y solo si alguien lo pregunta: quien quiere saber el canal no lo paga.
 */
final class CalendarWhatsApp
{
    public const MISSING = 'missing';

    public const REVIEW = 'review';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const PAUSED = 'paused';

    /** De la que más sirve a la que menos: con varias copias de la misma plantilla, cuenta la mejor. */
    private const BEST = [self::APPROVED, self::REVIEW, self::REJECTED, self::PAUSED, self::MISSING];

    /** @var array<string, array{status: string, template: Template|null, reason: string|null}>|null */
    private ?array $states = null;

    /**
     * @param  Collection<int, ChannelAccount>  $official  los números oficiales activos, el principal primero
     * @param  ChannelAccount|null  $account  por el que se manda a revisión; null si su WhatsApp no pasa por Meta (la demostración)
     */
    public function __construct(private readonly string $workspaceId, private readonly Collection $official, public readonly ?ChannelAccount $account) {}

    /** ¿Meta tiene que aprobarlas? En la demostración no: la campaña nombra la fecha sin preparar nada. */
    public function needsApproval(): bool
    {
        return $this->account !== null;
    }

    /** ¿La campaña de la fecha ya puede salir con esta plantilla? */
    public function ready(string $key): bool
    {
        return ! $this->needsApproval() || $this->state($key)['status'] === self::APPROVED;
    }

    /** La del negocio que Meta ya aprobó, para copiarla en la campaña; null si no la tiene. */
    public function approved(string $key): ?Template
    {
        $state = $this->state($key);

        return $state['status'] === self::APPROVED ? $state['template'] : null;
    }

    /** @return array{status: string, template: Template|null, reason: string|null} */
    public function state(string $key): array
    {
        $this->states ??= $this->load();

        return $this->states[$key] ?? ['status' => self::MISSING, 'template' => null, 'reason' => null];
    }

    /**
     * Lo que el calendario dice de una fecha, o null si no hay nada que preparar: no tiene plantilla propia o su WhatsApp no pasa por
     * Meta. `message` es lo que se mandaría a revisión, solo mientras falta mandarlo.
     *
     * @param  array{business_type: string, vertical: string|null, ...}  $profile
     * @return array{status: string, template_key: string, template_id: string|null, name: string, mention_of: string, reason: string|null, message: array{text: string, footer: string|null, buttons: list<array{type: string, text: string}>}|null}|null
     */
    public function present(?string $key, Workspace $workspace, array $profile): ?array
    {
        if ($key === null || ! $this->needsApproval()) {
            return null;
        }
        $state = $this->state($key);
        $entry = (array) TemplateLibrary::entry($key);
        $mention = self::mention($key);

        return [
            'status' => $state['status'],
            'template_key' => $key,
            'template_id' => $state['template']?->publicId(),
            'name' => (string) ($entry['name'] ?? ''),
            'mention_of' => (string) ($entry['mention_of'] ?? (str_starts_with($mention, 'el ') ? 'd'.$mention : 'de '.$mention)),
            'reason' => $state['reason'],
            'message' => $state['status'] === self::MISSING ? self::message($key, $state['template'], $workspace, $profile) : null,
        ];
    }

    /**
     * El mensaje completo que revisaría Meta: el de Plantillas, si el negocio ya lo tiene ahí, o el de la biblioteca.
     *
     * @param  array{business_type: string, vertical: string|null, ...}  $profile
     * @return array{text: string, footer: string|null, buttons: list<array{type: string, text: string}>}
     */
    private static function message(string $key, ?Template $template, Workspace $workspace, array $profile): array
    {
        $extras = SubmitWhatsAppTemplate::compose($template ?? new Template(['channel' => 'whatsapp', 'library_key' => $key]));

        return [
            'text' => $template->body_text ?? self::proposed($key, $workspace, $profile),
            'footer' => $extras['footer'],
            'buttons' => array_map(fn (array $b): array => ['type' => $b['type'], 'text' => $b['text']], $extras['buttons']),
        ];
    }

    /** La fecha dentro de una frase, con su artículo: «la Navidad», «el Día de la Madre», «Halloween». */
    public static function mention(string $key): string
    {
        $entry = TemplateLibrary::entry($key);

        return (string) ($entry['mention'] ?? $entry['name'] ?? '');
    }

    /**
     * El texto de la biblioteca para este negocio.
     *
     * @param  array{business_type: string, vertical: string|null, ...}  $profile
     */
    public static function proposed(string $key, Workspace $workspace, array $profile): string
    {
        $entry = (array) TemplateLibrary::entry($key);
        $industry = $workspace->getAttribute('industry');

        return TemplateLibrary::copy($entry, is_string($industry) ? $industry : null, TemplateLibrary::forServices($entry, $profile['business_type'], $profile['vertical']))['text'] ?? '';
    }

    /** @return array<string, array{status: string, template: Template|null, reason: string|null}> */
    private function load(): array
    {
        $templates = Template::query()->inLibrary()->where('workspace_id', $this->workspaceId)->whereIn('library_key', array_values(array_unique(CommercialCalendar::whatsapps())))
            ->where('status', '!=', 'archived')->orderBy('created_at')->orderBy('id')->get();
        // Con un cambio en revisión, la campaña llevaría el texto nuevo (`CampaignMessages::copy`) y tendría que esperarlo: cuenta ese.
        $linked = fn (Template $t): ?string => $t->wa_next_template_id ?? $t->wa_template_id;
        $ids = array_values(array_filter($templates->map($linked)->all()));
        $metas = $ids === [] ? new Collection : $this->reachable(WaTemplate::query()->where('workspace_id', $this->workspaceId)->whereIn('id', $ids)->get()->toBase()->keyBy('id'));
        $out = [];
        foreach ($templates as $template) {
            $key = (string) $template->library_key;
            $state = self::describe($template, $metas->get((string) $linked($template)));
            if (! isset($out[$key]) || self::rank($state['status']) < self::rank($out[$key]['status'])) {
                $out[$key] = $state;
            }
        }

        return $out;
    }

    /** @return array{status: string, template: Template, reason: string|null} */
    private static function describe(Template $template, ?WaTemplate $wa): array
    {
        $status = $wa === null ? self::MISSING : self::status($wa);
        $reason = $status === self::REJECTED ? strtoupper(trim((string) $wa?->rejected_reason)) : '';

        return ['status' => $status, 'template' => $template, 'reason' => in_array($reason, ['', 'NONE'], true) ? null : WhatsAppApproval::reason($reason)];
    }

    private static function status(WaTemplate $wa): string
    {
        return match (WhatsAppApproval::fromStatus($wa->status, $wa->name)['code'] ?? null) {
            null => self::APPROVED,
            WhatsAppApproval::PENDING => self::REVIEW,
            WhatsAppApproval::REJECTED => self::REJECTED,
            default => self::PAUSED,
        };
    }

    private static function rank(string $status): int
    {
        return (int) array_search($status, self::BEST, true);
    }

    /**
     * Las que un número de ahora puede enviar (como `WhatsAppSender::version`, sin consultar una por una): las de su cuenta de WhatsApp
     * Business y, de las que quedaron en la de otro que ya no está, la misma que se haya mandado a la de ahora. Las demás se quitan.
     *
     * @param  Collection<string, WaTemplate>  $metas
     * @return Collection<string, WaTemplate>
     */
    private function reachable(Collection $metas): Collection
    {
        $mine = $this->official->pluck('id')->all();
        $away = $metas->reject(fn (WaTemplate $wa): bool => in_array($wa->channel_account_id, $mine, true));
        if ($away->isEmpty()) {
            return $metas;
        }
        $wabas = $this->official->map(fn (ChannelAccount $a): ?string => $a->credential('waba_id'))->all();
        $same = ChannelAccount::query()->where('workspace_id', $this->workspaceId)->where('provider', 'meta_cloud')->whereIn('id', $away->pluck('channel_account_id')->unique()->all())->get()
            ->filter(fn (ChannelAccount $a): bool => $a->credential('waba_id') === null || in_array($a->credential('waba_id'), $wabas, true))->pluck('id')->all();
        $lost = $away->reject(fn (WaTemplate $wa): bool => in_array($wa->channel_account_id, $same, true));
        if ($lost->isEmpty()) {
            return $metas;
        }
        $here = WaTemplate::query()->where('workspace_id', $this->workspaceId)->whereIn('channel_account_id', $mine)->orderByDesc('updated_at')->get()
            ->sortBy(fn (WaTemplate $t): int => self::rank(self::status($t)))->groupBy(fn (WaTemplate $t): string => $t->language.WhatsAppSender::content($t->components));

        return $metas->map(fn (WaTemplate $wa): ?WaTemplate => $lost->has($wa->id) ? $here->get($wa->language.WhatsAppSender::content($wa->components))?->first() : $wa)->filter();
    }
}
