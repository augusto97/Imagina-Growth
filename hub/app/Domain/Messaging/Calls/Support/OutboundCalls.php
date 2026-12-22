<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Models\CallPermission;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Devolver la llamada desde el chat (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): **la** regla de si una persona del
 * equipo puede llamar ahora a la persona de ese chat y de cómo pedirle permiso. La usan `PlaceCall`,
 * `RequestCallPermission` y la bandeja (`GET inbox/conversations/{id}/calling`).
 *
 * - `purpose()`: `service` si la persona llamó a ese número en los últimos días del permiso temporal (devolverle la
 *   llamada); si no, `sales`: una llamada para vender es comercial y pasa por `SendPolicy::call` como un mensaje de
 *   marketing (horario legal, domingos, festivos y frecuencia).
 * - `blocker()`: por qué no se puede llamar ahora (sin la política), en el orden en que se le explica a la persona.
 * - `permissionTemplates()`: las plantillas sin archivar para pedir el permiso fuera de la ventana de 24 h (aprobadas en ese
 *   número y con el componente `call_permission_request`).
 *
 * La IA nunca llama ni pide el permiso: nada de esto está entre sus herramientas.
 */
final class OutboundCalls
{
    /** Cuánto se considera «en curso» una llamada del chat (después, el webhook o el cierre ya la terminaron). */
    public const LIVE_HOURS = 4;

    public function __construct(private readonly SendPolicy $policy) {}

    public static function purpose(string $accountId, string $contactId, ?CarbonInterface $at = null): string
    {
        $at = CarbonImmutable::instance($at ?? now());
        $days = max(1, (int) config('igr-messaging.meta.calls.permission.temporary_days', 7));
        $called = Call::query()->where('channel_account_id', $accountId)->where('contact_id', $contactId)
            ->where('direction', 'in')->where('started_at', '>', $at->subDays($days))->exists();

        return $called ? Call::SERVICE : Call::SALES;
    }

    /** El teléfono del contacto en E.164, o null. */
    public static function phone(?Contact $contact, ?Workspace $workspace = null): ?string
    {
        if ($contact === null) {
            return null;
        }
        $phone = $contact->getAttribute('phone');

        return is_string($phone) && $phone !== '' ? Phone::toE164($phone, strtoupper((string) ($workspace->country ?? 'CO'))) : null;
    }

    public function policyRequest(Workspace $workspace, Contact $contact, ChannelAccount $account, string $purpose): PolicyRequest
    {
        return new PolicyRequest(
            workspace: $workspace,
            contact: $contact,
            channel: Channel::WhatsApp,
            kind: $purpose === Call::SALES ? MessageKind::Marketing : MessageKind::Service,
            sourceType: 'call',
            account: $account,
            humanAgent: true,
        );
    }

    /** Lo que diría `SendPolicy` ahora (sin apartar el cupo de frecuencia). */
    public function policy(Workspace $workspace, Contact $contact, ChannelAccount $account, string $purpose): PolicyDecision
    {
        return $this->policy->call($this->policyRequest($workspace, $contact, $account, $purpose));
    }

    /**
     * Por qué no se puede llamar ahora, sin contar la política: null si nada lo impide.
     *
     * @return array{reason: string, message: string}|null
     */
    public static function blocker(ChannelAccount $account, Conversation $conversation, ?string $phone, ?CallPermission $permission, ?string $userId = null): ?array
    {
        $why = match (true) {
            ! CallingAccount::receives($account) => 'not_enabled',
            WhatsAppRestriction::blocks($account, WhatsAppRestriction::CALLS) => 'restricted', // 0.77.0
            $phone === null => 'no_phone',
            self::live($conversation) !== null => 'live',
            $userId !== null && self::busy($userId) => 'busy',
            ! CallPermissions::valid($permission) => match (CallPermissions::state($permission)['status']) {
                'expired' => 'expired',
                'denied' => 'denied',
                default => $permission?->ended_reason === 'unanswered' ? 'unanswered' : 'no_permission',
            },
            CallPermissions::connectedToday($account->id) >= CallPermissions::connectedPerDay() => 'daily_cap',
            default => null,
        };

        return $why === null ? null : ['reason' => $why, 'message' => self::message($why)];
    }

    public static function message(string $reason): string
    {
        return match ($reason) {
            'not_enabled' => __('Este número no tiene las llamadas de WhatsApp activadas.'),
            'restricted' => __('Meta no deja hacer llamadas desde este número por ahora. Mira el motivo en Conexiones.'),
            'no_phone' => __('Este contacto no tiene un número de WhatsApp.'),
            'live' => __('Ya hay una llamada en curso en este chat.'),
            'busy' => __('Ya estás en otra llamada.'),
            'no_permission' => __('Para llamarle necesitas su permiso: pídeselo con «¿Te podemos llamar?».'),
            'expired' => __('El permiso de 7 días ya venció: vuelve a pedírselo.'),
            'denied' => __('Dijo que no quiere llamadas. Puede cambiarlo desde WhatsApp.'),
            'unanswered' => __('El permiso se quitó porque no contestó 4 llamadas seguidas. Vuelve a pedírselo si hace falta.'),
            'daily_cap' => __('Este número ya hizo las :max llamadas conectadas de las últimas 24 horas (el límite de Meta).', ['max' => CallPermissions::connectedPerDay()]),
            'has_permission' => __('Ya tienes su permiso para llamarle.'),
            'request_limit' => __('Ya le pediste permiso hace poco: Meta deja pedirlo una vez al día y dos veces por semana.'),
            'needs_template' => __('La ventana de 24 horas está cerrada: para pedir permiso hace falta una plantilla aprobada con el botón de permiso para llamar.'),
            default => __('Ahora no se puede llamar.'),
        };
    }

    /** La llamada en curso de ese chat (sonando o contestada), si hay. */
    public static function live(Conversation $conversation): ?Call
    {
        return Call::query()->where('conversation_id', $conversation->id)->whereIn('status', [Call::RINGING, Call::ANSWERED])
            ->where('started_at', '>', now()->subHours(self::LIVE_HOURS))->orderByDesc('started_at')->first();
    }

    /** ¿Esa persona del equipo ya está en una llamada (una que hizo o contestó)? */
    public static function busy(string $userId): bool
    {
        return Call::query()->whereIn('status', [Call::RINGING, Call::ANSWERED])->where('started_at', '>', now()->subHours(self::LIVE_HOURS))
            ->where(fn ($q) => $q->where('placed_by', $userId)->orWhere(fn ($w) => $w->where('answered_by', $userId)->where('status', Call::ANSWERED)))
            ->exists();
    }

    /**
     * Las plantillas para pedir el permiso fuera de la ventana: de WhatsApp sin archivar (una de la biblioteca queda en
     * borrador enlazada a la aprobada, como en `TemplateRef::usableWhatsapp`), enlazadas con una aprobada de ese número
     * que tiene el componente `call_permission_request`.
     *
     * @return list<Template>
     */
    public static function permissionTemplates(ChannelAccount $account): array
    {
        $templates = Template::query()->inLibrary()->where('channel', 'whatsapp')->where('status', '!=', 'archived')->whereNotNull('wa_template_id')->orderBy('name')->get();
        if ($templates->isEmpty()) {
            return [];
        }
        $approved = WaTemplate::query()->where('channel_account_id', $account->id)->where('status', 'APPROVED')
            ->whereIn('id', $templates->pluck('wa_template_id')->all())->get()
            ->filter(fn (WaTemplate $wa) => self::asksPermission($wa))->keyBy('id');

        return array_values($templates->filter(fn (Template $t) => $approved->has((string) $t->wa_template_id))->all());
    }

    /** ¿La plantilla de Meta trae el componente de permiso para llamar? (Meta lo devuelve en mayúsculas al sincronizar.) */
    public static function asksPermission(WaTemplate $template): bool
    {
        foreach ((array) $template->components as $component) {
            if (is_array($component) && strtolower((string) ($component['type'] ?? '')) === WhatsAppInteractive::CALL_PERMISSION) {
                return true;
            }
        }

        return false;
    }

    /** El texto de fábrica de «¿Te podemos llamar?». */
    public static function defaultRequestText(Workspace $workspace): string
    {
        return __('Hola, somos :business. ¿Te podemos llamar por WhatsApp para ayudarte mejor?', ['business' => (string) $workspace->name]);
    }
}
