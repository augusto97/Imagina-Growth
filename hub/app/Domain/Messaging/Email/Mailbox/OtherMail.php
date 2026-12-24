<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\AccountRoute;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * «Otros correos» (0.96.0, docs/diseno/correo-que-entra.md §3): los que llegaron y no son un chat, para encontrar el que se esperaba. **Lo** que se
 * muestra de cada uno y quién lo ve:
 *
 * - Nada de afuera: el texto sin sus enlaces (van aparte, con el nombre del sitio al que llevan) y sin archivos. Del spam, solo quién y el asunto.
 * - Quien ve todos los chats, todos; los demás, los de las direcciones que no son de nadie en especial, las suyas y las de sus equipos.
 * - Los que traen con qué entrar a una cuenta (`MailAccess`), solo quien administra el negocio.
 */
final class OtherMail
{
    private const PAGE = 30;

    /** El asunto va cifrado: para buscar hay que leerlos. Con más, se sigue en la página que viene. */
    private const SCAN = 2000;

    private const CHUNK = 250;

    private const LINKS = 20;

    /** Lo de la lista, sin lo que decía cada uno: puede pesar. */
    private const COLUMNS = ['id', 'workspace_id', 'mailbox_id', 'state', 'kind', 'reason', 'writer', 'subject', 'envelope', 'received_at'];

    /**
     * @param  string  $userId  quien mira
     * @param  bool  $seesAll  ve los chats de todos
     * @param  bool  $manages  administra el negocio
     */
    public function __construct(private readonly Workspace $workspace, private readonly string $userId, private readonly bool $seesAll, private readonly bool $manages) {}

    /**
     * Los más recientes primero.
     *
     * @param  string|null  $reason  solo los de un motivo (`InboundEmail::REASONS`)
     * @param  string|null  $search  quién o el asunto
     * @return array{data: list<array<string, mixed>>, next: string|null}
     */
    public function page(?string $reason, ?string $search, ?string $cursor): array
    {
        $words = self::plain((string) $search);
        $size = $words === '' ? self::PAGE : self::CHUNK;
        $after = InboxCursor::decode($cursor, InboundEmail::ID_PREFIX);
        $rows = [];
        $read = 0;
        do {
            $query = InboxCursor::order($this->visible()->when($reason !== null, fn (Builder $q) => $q->where('reason', $reason)), 'received_at');
            if ($after !== null) {
                InboxCursor::after($query, $after, 'received_at');
            }
            $batch = $query->limit($size + 1)->get(self::COLUMNS);
            $more = false;
            foreach ($batch->take($size)->values() as $i => $email) {
                $read++;
                $after = ['at' => $email->received_at->toImmutable(), 'id' => $email->id];
                $more = $batch->count() > $i + 1;
                if ($words === '' || str_contains($this->findable($email), $words)) {
                    $rows[] = $email;
                }
                if (count($rows) === self::PAGE) {
                    break;
                }
            }
        } while ($more && count($rows) < self::PAGE && $read < self::SCAN);
        $boxes = $this->boxes();

        return ['data' => array_map(fn (InboundEmail $e): array => $this->row($e, $boxes), $rows),
            'next' => $more && $after !== null ? InboxCursor::encode($after['at'], PrefixedId::encode(InboundEmail::ID_PREFIX, $after['id'])) : null];
    }

    /** @return list<string> por qué no son un chat los que hay, para filtrar */
    public function reasons(): array
    {
        $there = $this->visible()->toBase()->distinct()->pluck('reason')->all();

        return array_values(array_filter(InboundEmail::REASONS, fn (string $r): bool => in_array($r, $there, true)));
    }

    /**
     * Uno que puede ver quien pregunta.
     *
     * @param  bool  $orChat  también si ya se volvió un chat: dos personas pueden decirlo a la vez
     */
    public function find(string $publicId, bool $orChat = false): ?InboundEmail
    {
        $id = PrefixedId::decode(InboundEmail::ID_PREFIX, $publicId);

        return $id !== null ? $this->visible([InboundEmail::OTHER, ...($orChat ? [InboundEmail::CHAT] : [])])->find($id) : null;
    }

    /** @return array<string, mixed> */
    public function read(InboundEmail $email): array
    {
        $hidden = $this->hidden($email);
        [$text, $links] = self::withoutLinks($hidden === null ? (string) ($email->content()['text'] ?? '') : '');
        $writer = $email->writer;

        return $this->row($email, $this->boxes()) + [
            // A quién se le contesta, si no es a quien lo mandó.
            'reply_to' => $writer !== null && $writer['email'] !== ($email->sender()['email'] ?? null) ? $writer : null,
            'signed' => $email->senderProven(),
            'text' => $text !== '' ? $text : null,
            'links' => $links,
            'files' => $hidden === null ? (int) ($email->envelope['files'] ?? 0) : 0,
            'hidden' => $hidden,
            'forwarded' => $email->reason === 'forwarded' ? ($email->envelope['passed'] ?? null) : null,
            'chat' => $this->chat($email),
            'can' => ['chat' => $this->problem($email) === null, 'remember' => MailSenders::rememberable($this->workspace, $email), 'confirm' => $email->reason === 'spam'],
            'deletes_at' => $email->received_at->toImmutable()->addDays(InboundEmail::KEEP_DAYS)->toIso8601String(),
        ];
    }

    /** Por qué este no se puede volver un chat, en palabras; null si se puede. */
    public function problem(InboundEmail $email): ?string
    {
        return match (true) {
            $this->hidden($email) === 'access' => (string) __('Este correo trae un código o un enlace para entrar a una cuenta. Solo lo puede abrir quien administra el negocio.'),
            $email->reason === 'virus' => (string) __('Este correo traía un virus y no se guardó.'),
            $email->reason === 'too_large' => (string) __('Este correo pesaba más de :mb MB y no se guardó. Pídele a quien lo mandó que lo envíe más liviano o con un enlace.', ['mb' => intdiv(ReceiveEmail::MAX_BYTES, 1024 * 1024)]),
            $email->reason === 'no_sender' => (string) __('Este correo no dice quién lo escribió: no hay a quién contestarle.'),
            $email->reason === 'bounce' => (string) __('Es el aviso de un correo que no se pudo entregar: no hay a quién contestarle.'),
            $email->reason === 'duplicate' => (string) __('Este correo ya está en un chat.'),
            ! $email->stored => (string) __('Este correo ya no está guardado.'),
            default => null,
        };
    }

    /** El chat donde está: el suyo, o el del mismo correo si llegó también a otra dirección. */
    public function chat(InboundEmail $email): ?string
    {
        $id = $email->conversation_id ?? ($email->reason === 'duplicate'
            ? InboundEmail::query()->where('mail_key', $email->mail_key)->where('state', InboundEmail::CHAT)->whereNotNull('conversation_id')->orderBy('id')->value('conversation_id') : null);

        return is_string($id) ? PrefixedId::encode(Conversation::ID_PREFIX, $id) : null;
    }

    /** Por qué no se muestra lo que dice: `spam`, `virus`, `too_large` o `access` (`MailAccess`). */
    public function hidden(InboundEmail $email): ?string
    {
        return in_array($email->reason, ['spam', 'virus', 'too_large'], true) ? $email->reason : (! $this->manages && ($email->envelope['access'] ?? false) === true ? 'access' : null);
    }

    /** Por lo que se encuentra: quién, a quién se le contesta y el asunto. */
    private function findable(InboundEmail $email): string
    {
        return self::plain(implode(' ', [$email->sender()['name'] ?? '', $email->sender()['email'] ?? '', $email->writer['name'] ?? '', $email->writer['email'] ?? '', $this->subject($email)]));
    }

    private function subject(InboundEmail $email): string
    {
        return $this->hidden($email) === 'access' ? MailAccess::covered((string) $email->subject) : (string) $email->subject;
    }

    /**
     * @param  array<string, string>  $boxes
     * @return array<string, mixed>
     */
    private function row(InboundEmail $email, array $boxes): array
    {
        return ['id' => $email->publicId(), 'from' => $email->sender(), 'subject' => $this->subject($email), 'mailbox' => $boxes[$email->mailbox_id] ?? null,
            'at' => $email->received_at->toIso8601String(), 'reason' => $email->reason];
    }

    /**
     * @param  list<string>  $states
     * @return Builder<InboundEmail>
     */
    private function visible(array $states = [InboundEmail::OTHER]): Builder
    {
        $query = InboundEmail::query()->whereIn('state', $states);
        if ($this->seesAll) {
            return $query;
        }
        $accounts = ChannelAccount::query()->where('provider', ChannelAccount::MAILBOX)->get(['id', 'workspace_id'])->filter(fn (ChannelAccount $a): bool => $this->theirs(AccountRoute::of($this->workspace, $a->publicId())))->modelKeys();

        return $query->whereIn('mailbox_id', InboundMailbox::query()->whereIn('channel_account_id', $accounts)->select('id'));
    }

    /** @param array{user?: string, team?: string}|null $to a quién le llega esa dirección */
    private function theirs(?array $to): bool
    {
        return $to === null || (isset($to['team'])
            ? in_array(PrefixedId::decode(InboxTeam::ID_PREFIX, $to['team']), InboxTeam::idsOf($this->userId), true)
            : PrefixedId::decode(User::ID_PREFIX, (string) ($to['user'] ?? '')) === $this->userId);
    }

    /** @return array<string, string> el nombre de cada dirección («Ventas») */
    private function boxes(): array
    {
        $names = ChannelAccount::query()->where('provider', ChannelAccount::MAILBOX)->pluck('display_name', 'id');

        return InboundMailbox::query()->get(['id', 'workspace_id', 'channel_account_id'])->mapWithKeys(fn (InboundMailbox $b): array => [$b->id => (string) $names->get($b->channel_account_id)])->all();
    }

    /**
     * El texto con el nombre del sitio en vez de cada enlace: los de un boletín son largos y no dejan leer.
     *
     * @return array{0: string, 1: list<array{host: string, url: string}>}
     */
    private static function withoutLinks(string $text): array
    {
        $links = [];
        $text = (string) preg_replace_callback('~\(?https?://([^\s<>()/?#:]+)[^\s<>()]*\)?~iu', function (array $m) use (&$links): string {
            $url = trim($m[0], '().,;:!?"\'»”');
            $host = Str::lower((string) preg_replace('/^www\./i', '', $m[1]));
            $links[$url] ??= ['host' => $host, 'url' => $url];

            return '['.$host.']'.(preg_match('/[.,;:!?]+$/', rtrim($m[0], ')'), $end) === 1 ? $end[0] : '');
        }, $text);

        return [trim($text), array_slice(array_values($links), 0, self::LINKS)];
    }

    private static function plain(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }
}
