<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Http;

use App\Domain\BankNotices\Actions\TeachBankNotice;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Reading\NoticeReader;
use App\Domain\BankNotices\Support\AutoConfirm;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Cobros → «Avisos del banco» (0.96.0, docs/diseno/correo-que-entra.md §5): lo que configura quien administra el negocio. Los bancos que ya se
 * reconocen, los avisos que falta enseñar y los que no se pudieron comprobar.
 */
final class BankNoticesController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET bank-notices */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(BankNoticesPresenter::settings($this->current->get(), Gate::allows('ws.manageWorkspace'), InboxAccess::seesAll()));
    }

    /** GET bank-notices/payments/{payment}/words: el aviso, palabra por palabra. */
    public function words(string $payment): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['data' => TeachBankNotice::words($this->find($payment)) ?? abort(410, __('El correo de este aviso ya se borró. Enséñanos con el próximo que llegue.'))]);
    }

    /** POST bank-notices/payments/{payment}/check {fields, value?}: qué se entendió, sin guardar. */
    public function check(Request $request, string $payment, TeachBankNotice $teach): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        [$fields, $value] = self::taught($request);

        return response()->json(['data' => $teach->check($this->current->get(), $this->find($payment), $fields, $value)]);
    }

    /** POST bank-notices/payments/{payment}/teach {fields, value?, name?} */
    public function teach(Request $request, string $payment, TeachBankNotice $teach): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        [$fields, $value] = self::taught($request);
        $name = $request->validate(['name' => ['nullable', 'string', 'max:80']])['name'] ?? null;

        return response()->json(['read' => $teach->handle($this->current->get(), $this->find($payment), $fields, $value, $name, InboxAccess::userId($request))]);
    }

    /** POST bank-notices/payments/{payment}/ignore: «No es plata que entra». */
    public function ignore(Request $request, string $payment, TeachBankNotice $teach): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['read' => $teach->ignore($this->current->get(), $this->find($payment), InboxAccess::userId($request))]);
    }

    /** DELETE bank-notices/payments/{payment}: quita uno que no se pudo comprobar o que no se va a enseñar. */
    public function forget(string $payment): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $this->find($payment);
        abort_unless(in_array($model->state, [BankPayment::UNPROVEN, BankPayment::UNREAD], true), 409, __('Este aviso ya se resolvió.'));
        TeachBankNotice::drop($model);

        return response()->json(['ok' => true]);
    }

    /** PATCH bank-notices/senders/{sender} {name?, auto_confirm?, auto_cap?} */
    public function update(Request $request, string $sender): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        [$ws, $model] = [$this->current->get(), $this->sender($sender)];
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:1', 'max:80'], 'auto_confirm' => ['sometimes', 'boolean'], 'auto_cap' => ['sometimes', 'numeric', 'min:1', 'max:999999999']]);
        $on = $data['auto_confirm'] ?? null;
        if ($on === true && ! $model->auto_confirm && AutoConfirm::offer($model) !== 'ready') {
            throw ValidationException::withMessages(['auto_confirm' => AutoConfirm::offer($model) === 'unsigned'
                ? __('Los correos de este banco no dicen de forma comprobable a quién van. Por eso los confirma una persona.')
                : __('Primero confirma :count pagos seguidos de este banco sin corregir ninguno.', ['count' => AutoConfirm::NEEDED])]);
        }
        $model->fill(array_intersect_key($data, array_flip(['name', 'auto_confirm', 'auto_cap'])));
        if ($on === true) {
            $model->forceFill(['auto_cap' => $model->auto_cap ?? AutoConfirm::cap($ws->currency), 'auto_by' => InboxAccess::userId($request), 'auto_at' => now(), 'auto_off_reason' => null, 'auto_off_at' => null]);
        }
        $model->save();
        $this->audit->handle('bank_notice.updated', $model, ['name' => $model->name, 'auto_confirm' => $model->auto_confirm, 'auto_cap' => $model->auto_cap], $ws->id);

        return response()->json(['data' => BankNoticesPresenter::sender($model->load('patterns'), $ws)]);
    }

    /** DELETE bank-notices/senders/{sender}: se deja de leer ese banco. Los pagos que ya avisó se quedan. */
    public function remove(string $sender): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $ws = $this->current->get();
        $model = $this->sender($sender);
        DB::transaction(function () use ($ws, $model): void {
            $model->patterns()->where('workspace_id', $ws->id)->delete();
            BankPayment::query()->where('workspace_id', $ws->id)->where('sender_id', $model->id)->update(['sender_id' => null]);
            $this->audit->handle('bank_notice.removed', $model, ['name' => $model->name, 'domain' => $model->domain], $ws->id);
            $model->delete();
        });

        return response()->json(['ok' => true]);
    }

    private function find(string $id): BankPayment
    {
        return BankPayment::findByPublicId($id) ?? abort(404);
    }

    private function sender(string $id): BankNoticeSender
    {
        return BankNoticeSender::findByPublicId($id) ?? abort(404);
    }

    /** @return array{0: array<string, array{0: int, 1: int}>, 1: string|null} */
    private static function taught(Request $request): array
    {
        $rules = ['fields' => ['required', 'array:'.implode(',', NoticeReader::FIELDS)], 'fields.amount' => ['required'], 'value' => ['nullable', 'numeric', 'min:0']];
        foreach (NoticeReader::FIELDS as $field) {
            $rules['fields.'.$field] = [...($rules['fields.'.$field] ?? ['nullable']), 'array', 'size:2'];
            $rules["fields.{$field}.*"] = ['integer', 'min:0', 'max:5000'];
        }
        $data = $request->validate($rules, ['fields.amount.required' => __('Toca el valor que te pagaron.')]);

        /** @var array<string, array{0: int, 1: int}> $fields */
        $fields = array_map(fn (array $at): array => [(int) $at[0], (int) $at[1]], array_filter($data['fields']));

        return [$fields, isset($data['value']) ? number_format((float) $data['value'], 2, '.', '') : null];
    }
}
