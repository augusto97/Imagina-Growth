<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\WhatsAppLink;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Recommendations\Models\OnsiteBanner;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Sites\Models\Site;
use App\Domain\Strategies\Models\WorkspaceStrategy;
use App\Domain\Templates\Models\Template;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * Qué se tocó en cada entrada del registro de actividad (0.84.0): «Publicó una automatización» no decía cuál.
 *
 * - **Una cosa del negocio** (una campaña, un formulario, un servicio): su nombre de hoy y dónde se abre. Si ya no existe, el
 *   nombre que tenía cuando se registró (`subject_name`, que guarda `masked`), sin enlace.
 * - **Alguien del equipo**: su nombre, que quien ve el registro ya ve en «Equipo».
 * - **Algo de un cliente** (un contacto, un lead, una cita, un pedido): nunca su nombre; solo el enlace a su ficha o a su chat.
 *
 * Todo en lote (una consulta por tipo y por página) y siempre dentro del espacio de trabajo.
 */
final class AuditSubjects
{
    /**
     * Las cosas: su campo de nombre y, si tienen pantalla propia, cuál (`{id}`: el ID público).
     *
     * @var array<class-string<Model>, array{0: string, 1: string|null}>
     */
    private const THINGS = [
        Campaign::class => ['name', 'campanas/{id}'],
        Flow::class => ['name', 'flujos/{id}'],
        Segment::class => ['name', 'segmentos/{id}'],
        Template::class => ['name', 'plantillas/{id}'],
        WaTemplate::class => ['name', 'canales/plantillas-whatsapp'],
        OnsiteWidget::class => ['name', 'en-el-sitio/{id}'],
        OnsiteBanner::class => ['name', null],
        LandingPage::class => ['name', 'paginas-de-captura/{id}'],
        WhatsAppLink::class => ['name', 'whatsapp-qr'],
        LeadAdSource::class => ['name', 'leads-de-anuncios'],
        QuoteCalculator::class => ['name', 'en-el-sitio/cotizador/{id}'],
        BookingService::class => ['name', 'agenda?pestana=servicios'],
        BookingPackage::class => ['name', 'agenda?pestana=paquetes'],
        BookingStaff::class => ['name', 'agenda?pestana=personas'],
        Site::class => ['name', 'sitios/{id}'],
        ChannelAccount::class => ['display_name', 'conexiones'],
        ApiClient::class => ['name', 'integraciones'],
        WebhookSubscription::class => ['name', 'integraciones'],
        AudienceSync::class => ['name', 'medicion'],
        ContactBoard::class => ['name', 'tableros'],
        ContactField::class => ['label', null],
        ContactRelationshipType::class => ['name', null],
        InboxTeam::class => ['name', null],
        QuickReply::class => ['title', null],
        ChatQuestionSet::class => ['name', null],
        AgentProfile::class => ['name', 'bandeja/agente'],
        AgentProcedure::class => ['name', 'bandeja/agente'],
        AgentAction::class => ['name', 'bandeja/agente'],
        AgentApp::class => ['name', 'bandeja/agente'],
        AgentTestCase::class => ['name', 'bandeja/agente'],
        KnowledgeSource::class => ['title', 'bandeja/agente'],
        LoyaltyReward::class => ['name', 'fidelizacion'],
        LeadPipeline::class => ['name', null],
        LeadQualificationSet::class => ['name', null],
        LeadImport::class => ['filename', 'leads/importar/{id}'],
        Insight::class => ['title', 'hallazgos/{id}'],
        WorkspaceStrategy::class => ['strategy_key', 'estrategias/{key}'],
        AgencyTemplate::class => ['name', null],
    ];

    /** Lo que es de un cliente (con `contact_id`): se abre su ficha. */
    private const OF_A_CLIENT = [
        Lead::class, Appointment::class, BookingHold::class, PackagePurchase::class, Order::class, PaymentLink::class,
        LedgerEntry::class, DataRequest::class, ChatTask::class,
    ];

    /** Con qué clave se guarda el nombre que tenía la cosa al registrarse. */
    public const NAME = 'subject_name';

    /** Las claves que dicen cómo se llama la cosa: dentro de sus propios cambios no son datos personales. */
    private const OWN_NAME = ['name', 'title', 'label'];

    /**
     * Los cambios como se guardan: los datos personales, tapados; cómo se llama una cosa del negocio, no (sin eso, el registro no
     * dice qué se tocó), y con el nombre que tiene ahora por si después se borra.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function masked(?Model $subject, array $changes): array
    {
        $masked = Pii::mask($changes);
        $masked = is_array($masked) ? $masked : [];
        if ($subject === null || ! isset(self::THINGS[$subject::class])) {
            return $masked;
        }
        foreach (self::OWN_NAME as $key) {
            if (is_string($changes[$key] ?? null)) {
                $masked[$key] = $changes[$key];
            }
            foreach (['before', 'after'] as $side) {
                if (is_array($changes[$side] ?? null) && is_string($changes[$side][$key] ?? null) && is_array($masked[$side] ?? null)) {
                    $masked[$side][$key] = $changes[$side][$key];
                }
            }
        }
        $name = self::nameOf($subject);

        return $name !== null ? [...$masked, self::NAME => $name] : $masked;
    }

    /**
     * Lo que tocó cada entrada de la página.
     *
     * @param  Collection<int, AuditLog>  $logs
     * @return array<int, array{name: string|null, path: string|null, kind: string}|null> por ID de la entrada
     */
    public static function of(Collection $logs, string $workspaceId): array
    {
        $found = [];
        foreach ($logs->groupBy(fn (AuditLog $log): string => (string) $log->getAttribute('subject_type')) as $type => $group) {
            $ids = array_values(array_unique($group->map(fn (AuditLog $log): string => (string) $log->getAttribute('subject_id'))->filter()->all()));
            if ($type !== '' && $ids !== []) {
                $found[$type] = self::resolve((string) $type, $ids, $workspaceId);
            }
        }
        $out = [];
        foreach ($logs as $log) {
            $type = (string) $log->getAttribute('subject_type');
            $was = is_array($log->changes) ? ($log->changes[self::NAME] ?? null) : null;
            $out[(int) $log->id] = $found[$type][(string) $log->getAttribute('subject_id')]
                ?? (is_string($was) && $was !== '' ? ['name' => $was, 'path' => null, 'kind' => 'thing'] : null);
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{name: string|null, path: string|null, kind: string}>
     */
    private static function resolve(string $type, array $ids, string $workspaceId): array
    {
        foreach (self::THINGS as $class => [$field, $path]) {
            if (class_basename($class) === $type) {
                return self::things($class, $field, $path, $ids, $workspaceId);
            }
        }
        foreach (self::OF_A_CLIENT as $class) {
            if (class_basename($class) === $type) {
                $contacts = $class::query()->where('workspace_id', $workspaceId)->whereKey($ids)->whereNotNull('contact_id')->pluck('contact_id', 'id')->all();

                return self::clients($contacts, $workspaceId);
            }
        }

        return match ($type) {
            'Contact' => self::clients(array_combine($ids, $ids), $workspaceId),
            'Conversation' => Conversation::query()->where('workspace_id', $workspaceId)->whereKey($ids)->pluck('id')
                ->mapWithKeys(fn ($id): array => [(string) $id => ['name' => null, 'path' => 'bandeja/'.PrefixedId::encode(Conversation::ID_PREFIX, (string) $id), 'kind' => 'chat']])->all(),
            'User' => User::query()->whereKey($ids)
                ->whereIn('id', fn ($q) => $q->select('user_id')->from('workspace_user')->where('workspace_id', $workspaceId))
                ->pluck('name', 'id')->filter(fn ($name): bool => trim((string) $name) !== '')
                ->map(fn ($name): array => ['name' => (string) $name, 'path' => 'equipo', 'kind' => 'team'])->all(),
            default => [],
        };
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<string>  $ids
     * @return array<string, array{name: string|null, path: string|null, kind: string}>
     */
    private static function things(string $class, string $field, ?string $path, array $ids, string $workspaceId): array
    {
        if ($class === AgencyTemplate::class) {
            return []; // Es de la agencia, no del negocio: queda el nombre que se guardó.
        }
        $kept = in_array(SoftDeletes::class, class_uses_recursive($class), true);
        /** @var Builder<Model> $query */
        $query = $class::query();
        if ($kept) {
            $query->withoutGlobalScope('Illuminate\Database\Eloquent\SoftDeletingScope');
        }
        $out = [];
        foreach ($query->where('workspace_id', $workspaceId)->whereKey($ids)->get(['id', $field, ...($kept ? ['deleted_at'] : [])]) as $thing) {
            $name = self::nameOf($thing);
            $gone = $kept && $thing->getAttribute('deleted_at') !== null;
            $id = (string) $thing->getKey();
            $out[$id] = [
                'name' => $name,
                'path' => $gone || $path === null ? null : strtr($path, ['{id}' => method_exists($thing, 'publicId') ? $thing->publicId() : $id, '{key}' => (string) $thing->getAttribute($field)]),
                'kind' => 'thing',
            ];
        }

        return array_filter($out, fn (array $row): bool => $row['name'] !== null);
    }

    /** Cómo se llama una cosa del negocio; null si no es una cosa o no tiene nombre. */
    private static function nameOf(Model $thing): ?string
    {
        $field = self::THINGS[$thing::class][0] ?? null;
        if ($field === null) {
            return null;
        }
        $name = trim((string) $thing->getAttribute($field));
        if ($thing instanceof WorkspaceStrategy) {
            $text = __('strategies.items.'.$name.'.name');
            $name = is_string($text) && ! str_starts_with($text, 'strategies.') ? $text : '';
        }

        return $name === '' ? null : mb_substr($name, 0, 120);
    }

    /**
     * @param  array<array-key, mixed>  $contacts  ID de la fila → ID del contacto
     * @return array<string, array{name: null, path: string, kind: string}>
     */
    private static function clients(array $contacts, string $workspaceId): array
    {
        $alive = array_flip(Contact::query()->where('workspace_id', $workspaceId)->whereKey(array_values(array_unique($contacts)))->pluck('id')->all());
        $out = [];
        foreach ($contacts as $id => $contact) {
            if (isset($alive[$contact])) {
                $out[(string) $id] = ['name' => null, 'path' => 'contactos/'.PrefixedId::encode(Contact::ID_PREFIX, (string) $contact), 'kind' => 'client'];
            }
        }

        return $out;
    }
}
