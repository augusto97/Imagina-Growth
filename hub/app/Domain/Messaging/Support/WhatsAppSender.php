<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Support\WhatsAppApproval;
use Illuminate\Support\Facades\DB;

/**
 * **Desde qué número sale una plantilla de WhatsApp** cuando el negocio tiene varios (0.77.0). En Meta una plantilla es de
 * la cuenta de WhatsApp Business (WABA), no del número: los números de una misma cuenta la comparten y uno de otra cuenta no
 * la tiene, aunque el nombre sea igual (Meta rechazaba cada envío).
 *
 * - `version`: la plantilla de Meta que vale en ese número. La enlazada si es de su misma cuenta; si no, la de su cuenta
 *   con el mismo texto y los mismos botones (la que se mandó a revisión también allá); null si no hay.
 * - `pick`: sin un número elegido, el del último chat con esa persona si la puede enviar; si no, el principal; y si
 *   tampoco, otro donde esté aprobada. Un número no oficial solo entra si es el principal, como siempre.
 *
 * Guarda lo leído: se crea uno por envío o por revisión, no se comparte entre negocios.
 */
final class WhatsAppSender
{
    /** @var list<ChannelAccount>|null */
    private ?array $numbers = null;

    /** @var array<string, array{wa: WaTemplate|null, text: bool}|null> */
    private array $templates = [];

    /** @var array<string, WaTemplate|null> */
    private array $versions = [];

    /** @var array<string, string|null> contacto → número de su último chat */
    private array $chats = [];

    public function __construct(private readonly string $workspaceId) {}

    /**
     * Los números de WhatsApp por los que se puede enviar, el principal primero (`ChannelAccount::defaultFor`).
     *
     * @return list<ChannelAccount>
     */
    public function numbers(): array
    {
        return $this->numbers ??= array_values(ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)
            ->where('channel', Channel::WhatsApp->value)->whereIn('status', ChannelAccount::CONNECTED)
            ->orderByDesc('is_default')->orderBy('created_at')->get()->filter(fn (ChannelAccount $a): bool => $a->acceptsSends())->all());
    }

    /**
     * Los que se pueden elegir en una campaña o una automatización: los que mandan plantillas de Meta.
     *
     * @return list<array{id: string, name: string, phone: string|null, is_default: bool}>
     */
    public function choices(): array
    {
        $main = $this->numbers()[0] ?? null;

        return array_values(array_map(
            fn (ChannelAccount $a): array => ['id' => $a->publicId(), 'name' => $a->display_name, 'phone' => $a->identity, 'is_default' => $a->id === $main?->id],
            array_filter($this->numbers(), self::official(...)),
        ));
    }

    /** ¿Manda plantillas de Meta? Los demás (Imagina Whats, Zender) componen el texto. */
    public static function official(ChannelAccount $account): bool
    {
        return isset(DriverRegistry::PROVIDERS[$account->provider]) && app(DriverRegistry::class)->capabilitiesOf($account)->templates;
    }

    /** La plantilla de Meta que vale en ese número, o null si en su cuenta no existe. */
    public function version(ChannelAccount $account, string $templateId): ?WaTemplate
    {
        $linked = $this->template($templateId)['wa'] ?? null;
        if ($linked === null || $linked->channel_account_id === $account->id || ! self::official($account)) {
            return $linked;
        }
        $key = $account->id.':'.$linked->id;
        if (array_key_exists($key, $this->versions)) {
            return $this->versions[$key];
        }

        return $this->versions[$key] = $this->sharesAccount($account, $linked) ? $linked : $this->twin($account, $linked);
    }

    /** ¿Ese número puede enviar la plantilla ya? Aprobada en su cuenta o, sin Meta de por medio, con el texto escrito. */
    public function sends(ChannelAccount $account, string $templateId): bool
    {
        $wa = $this->version($account, $templateId);
        if ($wa !== null) {
            return strtoupper($wa->status) === 'APPROVED';
        }
        $template = $this->template($templateId);

        return $template !== null && $template['wa'] === null && $template['text'] && WhatsAppApproval::textOnly($this->workspaceId);
    }

    /** ¿La plantilla es de otra cuenta de Meta y en la de este número no está? Entonces nunca se envía por él. */
    public function elsewhere(ChannelAccount $account, string $templateId): bool
    {
        return ($this->template($templateId)['wa'] ?? null) !== null && $this->version($account, $templateId) === null;
    }

    /**
     * El número para esta persona cuando nadie eligió uno, o null si no hay WhatsApp conectado. Si ninguno puede enviar la
     * plantilla devuelve el principal, y quien envía dice por qué no sale.
     */
    public function pick(?string $contactId, string $templateId, bool $commercial, ?string $sourceType = null): ?ChannelAccount
    {
        $numbers = $this->numbers();
        $main = $numbers[0] ?? null;
        if ($main === null || count($numbers) === 1) {
            return $main;
        }
        $able = fn (ChannelAccount $a): bool => ($a->isUnofficial() ? ! $commercial && $a->id === $main->id : true) && $this->sends($a, $templateId);
        // Un número con problemas, al que Meta le prohibió iniciar conversaciones o con la calidad baja (marketing): que haya sido
        // el del último chat no deja a la persona sin mensaje. Lo del principal sí espera: no se cambia de número a escondidas.
        $healthy = fn (ChannelAccount $a): bool => $a->problem === null && ! WhatsAppRestriction::blocks($a, WhatsAppRestriction::START)
            && (! $commercial || ! SendPolicy::lowQuality($a, $sourceType));
        $chat = $contactId !== null ? $this->lastChat($contactId) : null;
        foreach ($numbers as $number) {
            if ($number->id === $chat && $able($number) && $healthy($number)) {
                return $number;
            }
        }
        if ($able($main)) {
            return $main;
        }
        $others = array_values(array_filter($numbers, $able));

        return array_values(array_filter($others, $healthy))[0] ?? $others[0] ?? $main;
    }

    /**
     * El último chat de muchas personas en una consulta (la revisión de una campaña).
     *
     * @param  list<string>  $contactIds
     */
    public function preload(array $contactIds): void
    {
        if (count($this->numbers()) < 2 || $contactIds === []) {
            return;
        }
        $this->chats += array_fill_keys($contactIds, null);
        $rows = Conversation::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)->whereIn('channel_account_id', $this->numberIds())
            ->whereIn('contact_id', $contactIds)->whereNotNull('last_message_at')->orderBy('last_message_at')->toBase()->get(['contact_id', 'channel_account_id']);
        foreach ($rows as $row) {
            $this->chats[(string) $row->contact_id] = (string) $row->channel_account_id;
        }
    }

    private function lastChat(string $contactId): ?string
    {
        if (! array_key_exists($contactId, $this->chats)) {
            $this->preload([$contactId]);
        }

        return $this->chats[$contactId] ?? null;
    }

    /** @return list<string> */
    private function numberIds(): array
    {
        return array_map(fn (ChannelAccount $a): string => $a->id, $this->numbers());
    }

    /**
     * @return array{wa: WaTemplate|null, text: bool}|null
     */
    private function template(string $templateId): ?array
    {
        $pos = strrpos($templateId, '_');
        $id = strtoupper($pos === false ? $templateId : substr($templateId, $pos + 1));
        if (! array_key_exists($id, $this->templates)) {
            $row = DB::table('templates')->where('workspace_id', $this->workspaceId)->where('id', $id)->where('channel', Channel::WhatsApp->value)->first(['wa_template_id', 'body_text']);
            $this->templates[$id] = $row === null ? null : [
                'wa' => $row->wa_template_id !== null ? WaTemplate::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)->where('id', (string) $row->wa_template_id)->first() : null,
                'text' => trim((string) $row->body_text) !== '',
            ];
        }

        return $this->templates[$id];
    }

    /** ¿El número es de la misma cuenta de WhatsApp Business que la plantilla? Si no se sabe la cuenta, como antes: sí. */
    private function sharesAccount(ChannelAccount $account, WaTemplate $template): bool
    {
        $owner = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)->find($template->channel_account_id);
        $theirs = $owner?->credential('waba_id');
        $ours = $account->credential('waba_id');

        return $theirs === null || $ours === null || $theirs === $ours;
    }

    /** La misma plantilla (idioma, texto y botones) en la cuenta de ese número; la aprobada primero. */
    private function twin(ChannelAccount $account, WaTemplate $linked): ?WaTemplate
    {
        $waba = $account->credential('waba_id');
        $ids = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)->where('channel', Channel::WhatsApp->value)->where('status', '!=', 'disconnected')
            ->get()->filter(fn (ChannelAccount $a): bool => $a->id === $account->id || $a->credential('waba_id') === $waba)->pluck('id')->all();
        // El nombre lleva `_2` si allá ya había uno igual (`SubmitWhatsAppTemplate::freeName`).
        $base = preg_replace('/_\d+$/', '', $linked->name) ?? $linked->name;
        $same = WaTemplate::withoutWorkspaceScope()->where('workspace_id', $this->workspaceId)->whereIn('channel_account_id', $ids)
            ->where('language', $linked->language)->where('name', 'like', addcslashes($base, '%_\\').'%')
            ->orderByRaw("CASE WHEN status = 'APPROVED' THEN 0 WHEN status IN ('PENDING', 'IN_APPEAL') THEN 1 ELSE 2 END")->orderByDesc('updated_at')->limit(50)->get();
        $content = self::content($linked->components);

        return $same->first(fn (WaTemplate $t): bool => self::content($t->components) === $content);
    }

    /**
     * Lo que la persona lee: textos, formato y botones, sin los ejemplos que se mandan a revisión.
     *
     * @param  array<mixed>  $components
     */
    public static function content(array $components): string
    {
        $clean = function (array $value) use (&$clean): array {
            unset($value['example']);
            foreach ($value as $k => $v) {
                $value[$k] = is_array($v) ? $clean($v) : (is_string($v) && in_array($k, ['type', 'format'], true) ? strtoupper($v) : $v);
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };

        return (string) json_encode($clean($components), JSON_UNESCAPED_UNICODE);
    }
}
