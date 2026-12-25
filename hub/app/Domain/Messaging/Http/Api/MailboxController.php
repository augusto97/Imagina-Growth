<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Inbox\Support\AccountRoute;
use App\Domain\Messaging\Email\Mailbox\ConnectMailbox;
use App\Domain\Messaging\Email\Mailbox\GmailConfirmation;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailHost;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Conexiones → Correo → «Recibir correos aquí» (0.96.0, docs/diseno/correo-que-entra.md §2): las direcciones del negocio que se reenvían a la
 * bandeja. Se quitan como cualquier canal (`DELETE channels/{account_id}`).
 */
final class MailboxController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET mailboxes: `ready` dice si la plataforma ya puede recibir; sin eso, a los negocios no se les ofrece. `via`, quién los recibe: lo nombra su política de privacidad. */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');
        $ws = $this->current->get();

        return response()->json(['ready' => Mailboxes::ready(), 'via' => Reception::via(), 'max' => ConnectMailbox::MAX, 'auto_assign' => $ws->setting('inbox.auto_assign', true) !== false, 'data' => MailboxPresenter::all($ws)]);
    }

    /** POST mailboxes/check {email}: dónde está ese correo, antes de conectarlo. */
    public function check(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $email = BlindIndex::normalizeEmail((string) $request->validate(['email' => ['required', 'email:rfc', 'max:190']])['email']);
        $host = MailHost::of($email);

        return response()->json(['email' => $email, 'provider' => $host->provider, 'receives' => $host->receives]);
    }

    /** POST mailboxes {public_address, name, provider?, to?}: 201 si es nueva, 200 si ya se había tenido (`reconnected`). */
    public function store(Request $request, ConnectMailbox $connect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['public_address' => ['required', 'email:rfc', 'max:190'], 'name' => ['required', 'string', 'max:120'],
            'provider' => ['nullable', Rule::in(MailHost::ALL)], ...self::target()], [], self::names());
        $ws = $this->current->get();
        [$box, $reconnected] = $connect->handle($ws, (string) $data['public_address'], trim((string) $data['name']), $data['provider'] ?? null);
        $account = $this->account($box);
        if (array_key_exists('to', $data)) {
            AccountRoute::set($ws, $account->publicId(), self::to($data['to']));
        }
        $this->audit->handle('channel.mailbox_created', $account, ['name' => $account->display_name, 'provider' => $box->provider, 'again' => $reconnected], $ws->id);

        return response()->json(['data' => MailboxPresenter::one($ws, $box->refresh()), 'reconnected' => $reconnected], $reconnected ? 200 : 201);
    }

    /** PATCH mailboxes/{id} {name?, public_address?, provider?, to?, bank_notices?} */
    public function update(Request $request, string $mailbox): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $box = $this->find($mailbox);
        $data = $request->validate(['public_address' => ['sometimes', 'required', 'email:rfc', 'max:190'], 'name' => ['sometimes', 'required', 'string', 'max:120'],
            'provider' => ['sometimes', 'nullable', Rule::in(MailHost::ALL)], 'bank_notices' => ['sometimes', 'boolean'], ...self::target()], [], self::names());
        $ws = $this->current->get();
        $account = $this->account($box);
        if (isset($data['public_address'])) {
            $data['public_address'] = BlindIndex::normalizeEmail((string) $data['public_address']);
            $problem = ConnectMailbox::problem($data['public_address'], $box);
            if ($problem !== null) {
                throw ValidationException::withMessages(['public_address' => $problem]);
            }
            if ($data['public_address'] !== $box->public_address && ! array_key_exists('provider', $data)) {
                $data['provider'] = MailHost::of($data['public_address'])->provider;
            }
        }
        if (array_key_exists('to', $data)) {
            AccountRoute::set($ws, $account->publicId(), self::to($data['to']));
        }
        $before = $box->public_address;
        $box->fill(array_intersect_key($data, array_flip(['public_address', 'provider', 'bank_notices'])))->save();
        $account->forceFill(['display_name' => trim((string) ($data['name'] ?? $account->display_name)), 'identity' => $box->public_address])->save();
        if ($box->public_address !== $before) {
            Mailboxes::startOver($box);
        }
        // Qué cambió, no la dirección.
        $this->audit->handle('channel.mailbox_updated', $account, ['name' => $account->display_name, 'changed' => array_keys($data)], $ws->id);

        return response()->json(['data' => MailboxPresenter::one($ws, $box)]);
    }

    /**
     * GET mailboxes/{id}/live?since=…: lo que espera la pantalla mientras se conecta: el código de Gmail y el primer correo que llega. La hora
     * desde la que se mira (`now` de la primera respuesta) es la del servidor: el reloj del computador puede estar corrido.
     */
    public function live(Request $request, string $mailbox): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $box = $this->find($mailbox);
        $since = $request->validate(['since' => ['sometimes', 'date']])['since'] ?? null;
        $from = $since !== null ? max(CarbonImmutable::parse((string) $since), CarbonImmutable::now()->subDay()) : null;

        return response()->json(['now' => now()->toIso8601String(), 'confirmation' => GmailConfirmation::of($box), 'last' => $from !== null ? MailboxPresenter::latest($box, $from) : null]);
    }

    /** POST mailboxes/{id}/confirmed: «Ya lo confirmé»; el código se borra. */
    public function confirmed(string $mailbox): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        GmailConfirmation::forget($this->find($mailbox));

        return response()->json(['ok' => true]);
    }

    private function find(string $id): InboundMailbox
    {
        $box = InboundMailbox::findByPublicId($id) ?? abort(404);
        abort_if($this->account($box)->status === 'disconnected', 404);

        return $box;
    }

    private function account(InboundMailbox $box): ChannelAccount
    {
        return Mailboxes::account($box) ?? abort(404);
    }

    /**
     * @param  array<string, mixed>|null  $to
     * @return array{user?: string, team?: string}|null
     */
    private static function to(?array $to): ?array
    {
        return match (true) {
            $to === null => null,
            isset($to['team']) => ['team' => (string) $to['team']],
            default => ['user' => (string) ($to['user'] ?? '')],
        };
    }

    /** @return array<string, list<mixed>> a quién le llega: una persona, un equipo o nadie en especial (null) */
    private static function target(): array
    {
        return ['to' => ['sometimes', 'nullable', 'array:user,team'], 'to.user' => ['nullable', 'string', 'max:40'], 'to.team' => ['nullable', 'string', 'max:40']];
    }

    /** @return array<string, string> */
    private static function names(): array
    {
        return ['public_address' => __('correo'), 'name' => __('nombre')];
    }
}
