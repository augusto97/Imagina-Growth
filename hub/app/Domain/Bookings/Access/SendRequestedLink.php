<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Access;

use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\RateLimiter;

/**
 * «Pide tu enlace» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.9). La página responde lo mismo siempre y antes de
 * buscar a nadie: aquí se mira si ese correo es de alguien con un plan y, si lo es, le llega al correo que ya estaba guardado.
 * Cifrado en la cola: lleva un correo.
 */
final class SendRequestedLink implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $workspaceIdValue, public string $email)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(CurrentWorkspace $current, BookingRules $rules, BookingAccessLinks $links, SendAccessLink $send): void
    {
        $workspace = $current->get();
        $contact = Contact::query()->where('email_bidx', BlindIndex::email($workspace->id, $this->email))->whereNull('merged_into_id')->first();
        if ($contact === null || ! $rules->linkHelps($workspace, $contact)) {
            return;
        }
        // Por persona y día: nadie le llena el correo a otro pidiendo su enlace.
        $key = 'igr-booking-link:'.$workspace->id.':'.$contact->id;
        if (! RateLimiter::attempt($key, max(1, (int) config('igr-public.forms.booking_links_per_person_per_day', 3)), fn () => true, 86400)) {
            return;
        }
        $made = $links->create($workspace, $contact, 'page');
        $send->byEmail($workspace, $contact, $made['link'], $made['url']);
    }
}
