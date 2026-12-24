<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\DnsResolver;
use App\Support\Tenancy\CurrentWorkspace;
use ArrayObject;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;

/**
 * El correo que entra (0.96.0): Pinturas La 14 reenvía `ventas@tienda.co` a su dirección de la plataforma y responde con su cuenta de SES.
 *
 * @property InboundMailbox $box
 * @property ChannelAccount $mailbox la cuenta de la bandeja que recibe
 * @property ArrayObject<int, array<string, mixed>> $ses lo que se le pidió a Amazon
 * @property Closure $in corre algo con el negocio activo
 * @property string $api
 */
trait MailboxFixtures
{
    use MessagingFixtures;

    private int $mails = 0;

    public function setUpMailbox(): void
    {
        $this->setUpMessaging();
        Storage::fake('local');
        config(['igr-messaging.inbound_mail.domain' => 'correo.growth.test']);
        $this->ses = $this->fakeSes();
        $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
        $this->api = "/api/w/{$this->ws->publicId()}";
        $this->box = ($this->in)(fn () => Mailboxes::create($this->ws, 'Ventas', 'ventas@tienda.co'));
        $this->mailbox = Mailboxes::account($this->box) ?? throw new RuntimeException('El buzón no tiene su cuenta.');
        // El dominio de los clientes publica su llave: lo que se firma con ella queda comprobado.
        app()->instance(DnsResolver::class, new class extends DnsResolver
        {
            public function txt(string $name): array
            {
                return $name === 's1._domainkey.cliente.example' ? [MailKeys::record()] : [];
            }
        });
    }

    /**
     * Un correo entero, como llega.
     *
     * @param  (callable(Email): mixed)|null  $also  lo demás que lleva
     * @param  bool  $signed  con la firma de `cliente.example`
     */
    public function mail(string $text, string $from = 'Luisa Gómez <luisa@cliente.example>', string $subject = 'Pintura para la sala', ?callable $also = null, bool $signed = false): string
    {
        $email = (new Email)->from(Address::create($from))->to('ventas@tienda.co')->subject($subject)->text($text)->date(now()->toImmutable());
        $email->getHeaders()->addIdHeader('Message-ID', 'm'.(++$this->mails).'@cliente.example');
        if ($also !== null) {
            $also($email);
        }

        return ($signed ? (new DkimSigner(MailKeys::private(), 'cliente.example', 's1'))->sign($email) : $email)->toString();
    }

    /** El mismo hilo: contesta al correo con ese `Message-ID`. */
    public function replies(string ...$references): Closure
    {
        return function (Email $email) use ($references): void {
            $email->getHeaders()->addIdHeader('References', $references);
            $email->getHeaders()->addIdHeader('In-Reply-To', $references[count($references) - 1]);
        };
    }

    /** Uno de `tests/fixtures/mail`. */
    public static function sample(string $name): string
    {
        return (string) file_get_contents(base_path("tests/fixtures/mail/{$name}.eml"));
    }

    /** Llega a la dirección del buzón y la cola lo lee. */
    public function arrives(string $raw, ?InboundMailbox $box = null, bool $spam = false, bool $virus = false): InboundEmail
    {
        $emails = app(ReceiveEmail::class)->accept($raw, [Mailboxes::address($box ?? $this->box)], $spam, $virus);

        return isset($emails[0]) ? $this->mailNow($emails[0]) : throw new RuntimeException('El correo no era para ningún buzón.');
    }

    public function mailNow(InboundEmail $email): InboundEmail
    {
        return InboundEmail::withoutWorkspaceScope()->findOrFail($email->id);
    }

    /** @return Collection<int, Conversation> los chats del buzón, del más viejo al más nuevo */
    public function mailChats(): Collection
    {
        return Conversation::withoutWorkspaceScope()->where('channel_account_id', $this->mailbox->id)->orderBy('id')->get()->toBase();
    }

    /** @return Collection<int, Message> */
    public function mailMessages(string $chatId): Collection
    {
        return Message::withoutWorkspaceScope()->where('conversation_id', $chatId)->orderBy('id')->get()->toBase();
    }

    /** @param array<string, mixed> $more */
    public function answersMail(Conversation $chat, string $text, array $more = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/messages",
            $more + ['type' => 'text', 'text' => $text, 'client_id' => (string) Str::uuid()]);
    }

    /** El último correo que se le pidió a Amazon, leído como lo leería quien lo recibe. */
    public function lastSent(): InboundMail
    {
        $calls = array_values(array_filter($this->ses->getArrayCopy(), fn (array $c): bool => ($c['name'] ?? null) === 'SendEmail'));

        return MimeReader::read((string) ($calls[count($calls) - 1]['Content']['Raw']['Data'] ?? throw new RuntimeException('No salió ningún correo.')));
    }

    public function sentCount(): int
    {
        return count(array_filter($this->ses->getArrayCopy(), fn (array $c): bool => ($c['name'] ?? null) === 'SendEmail'));
    }
}
