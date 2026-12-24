<?php

declare(strict_types=1);

namespace App\Domain\Cases\Jobs;

use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseLimits;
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

/**
 * «Perdí el enlace de mi caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §4). La página contesta lo mismo siempre y antes de buscar: aquí se mira
 * si ese número de caso es de ese correo o ese teléfono y, si lo es, le llega **por donde se le avisa**, nunca a lo que se escribió ahora.
 * Cifrado en la cola: lleva un correo o un teléfono.
 */
final class SendLostCaseLink implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** @param  'email'|'phone'  $type */
    public function __construct(public string $workspaceIdValue, public int $number, public string $type, public string $value)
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

    public function handle(CurrentWorkspace $current, CaseMessenger $messenger): void
    {
        $workspace = $current->get();
        $case = SupportCase::query()->where('number', $this->number)->first();
        $contact = $case?->contact_id !== null ? Contact::query()->find($case->contact_id) : null;
        if ($case === null || $contact === null || ! $this->theirs($case, $contact)) {
            return;
        }
        // Por caso y día: nadie le llena el correo ni el WhatsApp a otro pidiendo su enlace. Dos toques seguidos, uno solo.
        if (CaseLimits::allow('link-now:'.$case->id, 1, 120) && CaseLimits::allow('link:'.$case->id, CaseLimits::max('links_per_case_per_day'))) {
            $messenger->link($workspace, $case, $this->type);
        }
    }

    /** Es el de la ficha o el que escribió al abrirlo. */
    private function theirs(SupportCase $case, Contact $contact): bool
    {
        $index = fn (string $value): string => $this->type === 'email' ? BlindIndex::email($case->workspace_id, $value) : BlindIndex::phone($case->workspace_id, $value);
        $asked = $index($this->value);
        $typed = $case->sender[$this->type] ?? null;

        return hash_equals($asked, (string) ($this->type === 'email' ? $contact->email_bidx : $contact->phone_bidx)) || ($typed !== null && hash_equals($asked, $index($typed)));
    }
}
