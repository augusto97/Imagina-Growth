<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Panel;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Queries\CaseDetail;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Support\CaseWriter;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Los pasos de un caso desde el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4). Todos los da `CaseDesk` y contestan el caso como quedó.
 *
 * - Lo que no se puede contesta 422 con el motivo y el caso como está hoy, para que la pantalla se ponga al día sin perder lo escrito.
 * - `since` es la última cosa de la historia que se había visto (`version`): si alguien lo cambió después, 409 y no se manda nada.
 * - Una nota y lo que se le escribe al cliente son dos direcciones distintas: no hay un interruptor que se pueda quedar mal puesto.
 */
final class CaseStepController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly CaseDesk $desk, private readonly CaseList $cases, private readonly CaseDetail $detail) {}

    /** PATCH cases/{case} {kind?, subject?, what?, order?, appointment?, reference?, since?}: solo lo que cambia */
    public function edit(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['kind' => ['sometimes', 'string', Rule::in(SupportCase::KINDS)], 'subject' => ['sometimes', 'nullable', 'string', 'max:'.CaseDesk::MAX_SUBJECT],
            'what' => ['sometimes', 'nullable', 'string', 'max:'.CaseDesk::MAX_TEXT], 'order' => ['sometimes', 'nullable', 'string', 'max:40'], 'appointment' => ['sometimes', 'nullable', 'string', 'max:40'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:60']],
            function (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase {
                $values = array_intersect_key($data, ['kind' => 1, 'subject' => 1, 'what' => 1, 'reference' => 1]);
                if (array_key_exists('order', $data) || array_key_exists('appointment', $data)) {
                    $values += self::about($c->contact_id !== null ? Contact::query()->find($c->contact_id) : null, $data['order'] ?? null, $data['appointment'] ?? null);
                }

                return $desk->edit($c, $values, $me);
            });
    }

    /** POST cases/{case}/seen: lo abrió. Lo que agregó el cliente deja de ser nuevo, y sus avisos de ese caso quedan leídos (`read`, cuántos) */
    public function seen(Request $request, string $case): JsonResponse
    {
        $me = InboxAccess::userId($request);
        $model = $this->desk->seen($this->find($request, $case), $me);

        return response()->json(['read' => Notice::query()->where('user_id', $me)->whereNull('read_at')->where('subject_type', 'case')->where('subject_id', $model->id)
            ->update(['read_at' => now(), 'updated_at' => now()])]);
    }

    /** POST cases/{case}/note {body?, files[]?, client_id?}: para el equipo */
    public function note(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, self::writes(), fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->note($c, (string) ($data['body'] ?? ''), self::files($request), $me, $data['client_id'] ?? null));
    }

    /** POST cases/{case}/tell {body?, files[]?, wait?, client_id?, since?}: para el cliente. `wait`: queda esperando lo que él conteste */
    public function tell(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, self::writes() + ['wait' => ['sometimes', 'boolean']], function (CaseDesk $desk, SupportCase $c, array $data, string $me) use ($request): SupportCase {
            $c = $desk->tell($c, (string) ($data['body'] ?? ''), self::files($request), $me, $data['client_id'] ?? null);

            return $request->boolean('wait') && $c->isOpen() ? $this->desk->wait($c, 'customer', null, $me) : $c;
        });
    }

    /** POST cases/{case}/assign {owner?: usr_…|null, team?: itm_…|null, since?} */
    public function assign(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['owner' => ['nullable', 'string', 'max:40'], 'team' => ['nullable', 'string', 'max:40']],
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->assign($c, self::id(User::ID_PREFIX, $data['owner'] ?? null), self::id(InboxTeam::ID_PREFIX, $data['team'] ?? null), $me));
    }

    /** POST cases/{case}/review: lo estamos mirando (deja de esperar) */
    public function review(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, [], fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->review($c, $me));
    }

    /** POST cases/{case}/wait {on: customer|other, check_on?: Y-m-d, since?} */
    public function wait(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['on' => ['required', Rule::in(SupportCase::WAITING_ON)], 'check_on' => ['nullable', 'date_format:Y-m-d']],
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->wait($c, $data['on'], $data['check_on'] ?? null, $me));
    }

    /** POST cases/{case}/step {key, done, tell?}: un paso de la lista */
    public function check(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['key' => ['required', 'string', 'max:20'], 'done' => ['required', 'boolean'], 'tell' => ['sometimes', 'boolean']],
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->step($c, $data['key'], $request->boolean('done'), $request->boolean('tell'), $me));
    }

    /** POST cases/{case}/extend {until: Y-m-d, reason, client_id?, since?}: más tiempo, contándoselo al cliente */
    public function extend(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['until' => ['required', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:'.CaseDesk::MAX_TEXT], 'client_id' => ['nullable', 'string', 'max:64']],
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->extend($c, $data['until'], (string) ($data['reason'] ?? ''), $me, $data['client_id'] ?? null));
    }

    /** POST cases/{case}/resolve {answer, files[]?, tell?, client_id?, since?} */
    public function resolve(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['answer' => ['nullable', 'string', 'max:'.CaseDesk::MAX_TEXT], 'tell' => ['sometimes', 'boolean']] + self::writes(),
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->resolve($c, (string) ($data['answer'] ?? ''), self::files($request), $request->boolean('tell', true), $me, $data['client_id'] ?? null));
    }

    /** POST cases/{case}/reopen {body?, files[]?, tell?, client_id?} */
    public function reopen(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, self::writes() + ['tell' => ['sometimes', 'boolean']],
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->reopen($c, 'team', $data['body'] ?? null, self::files($request), $request->boolean('tell', true), $me, $data['client_id'] ?? null));
    }

    /** POST cases/{case}/answer: la respuesta que propone la IA con lo que hay en el caso. No guarda nada */
    public function draft(Request $request, string $case, CaseWriter $writer): JsonResponse
    {
        return response()->json(['data' => $writer->answer($this->current->get(), $this->find($request, $case))]);
    }

    /** POST cases/{case}/cancel {reason, tell?, since?}: se abrió por error */
    public function cancel(Request $request, string $case): JsonResponse
    {
        return $this->step($request, $case, ['reason' => ['nullable', 'string', 'max:'.CaseDesk::MAX_TEXT], 'tell' => ['sometimes', 'boolean']],
            fn (CaseDesk $desk, SupportCase $c, array $data, string $me): SupportCase => $desk->cancel($c, (string) ($data['reason'] ?? ''), $request->boolean('tell', true), $me));
    }

    /**
     * Da el paso y contesta el caso como quedó; `data` null si con eso dejó de verlo (se lo pasó a otra persona).
     *
     * @param  array<string, mixed>  $rules
     * @param  Closure(CaseDesk, SupportCase, array<string, mixed>, string): SupportCase  $do
     */
    private function step(Request $request, string $publicId, array $rules, Closure $do): JsonResponse
    {
        $case = $this->find($request, $publicId);
        $data = $request->validate($rules + ['since' => ['nullable', 'string', 'max:40']]);
        $me = InboxAccess::userId($request);
        try {
            $do($this->desk->since(self::id(SupportCaseEvent::ID_PREFIX, $data['since'] ?? null), $me), $case, $data, $me);
        } catch (CaseRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'data' => $this->show($request, $publicId)], $e->reason === 'changed' ? 409 : 422);
        }

        return response()->json(['data' => $this->show($request, $publicId)]);
    }

    private function find(Request $request, string $publicId): SupportCase
    {
        Gate::authorize('ws.useInbox');

        return $this->cases->find($publicId, InboxAccess::userId($request), InboxAccess::seesAll()) ?? abort(404);
    }

    /** @return array<string, mixed>|null */
    private function show(Request $request, string $publicId): ?array
    {
        [$me, $all] = [InboxAccess::userId($request), InboxAccess::seesAll()];
        $case = $this->cases->find($publicId, $me, $all);

        return $case !== null ? $this->detail->for($this->current->get(), $case, $me, $all) : null;
    }

    /** @return array<string, mixed> lo que lleva cada cosa que se escribe */
    private static function writes(): array
    {
        return ['body' => ['nullable', 'string', 'max:'.CaseDesk::MAX_TEXT], 'files' => ['sometimes', 'array'], 'files.*' => ['file'], 'client_id' => ['nullable', 'string', 'max:64']];
    }

    /** @return list<UploadedFile> */
    public static function files(Request $request): array
    {
        return array_values(array_filter((array) $request->file('files', []), fn ($f): bool => $f instanceof UploadedFile));
    }

    /**
     * El pedido o la cita de los que habla, con el ID interno. Tienen que ser de esa persona.
     *
     * @return array{order_id: string|null, appointment_id: string|null}
     */
    public static function about(?Contact $contact, ?string $order, ?string $appointment): array
    {
        $ids = $contact !== null && ($order !== null || $appointment !== null) ? ExportContactData::contactIds($contact) : [];
        $orderId = $order !== null ? Order::query()->whereIn('contact_id', $ids)->find(self::id(Order::ID_PREFIX, $order))?->id : null;
        $appointmentId = $appointment !== null ? Appointment::query()->whereIn('contact_id', $ids)->find(self::id(Appointment::ID_PREFIX, $appointment))?->id : null;
        if (($order !== null && $orderId === null) || ($appointment !== null && $appointmentId === null)) {
            throw ValidationException::withMessages([$order !== null ? 'order' : 'appointment' => __('Eso no es de esta persona. Elige uno de la lista.')]);
        }

        return ['order_id' => $orderId, 'appointment_id' => $appointmentId];
    }

    /** El ID interno. Uno que no se entiende no se vuelve «ninguno»: se busca y no existe. */
    public static function id(string $prefix, ?string $publicId): ?string
    {
        return $publicId === null || $publicId === '' ? null : (PrefixedId::decode($prefix, $publicId) ?? '-');
    }
}
