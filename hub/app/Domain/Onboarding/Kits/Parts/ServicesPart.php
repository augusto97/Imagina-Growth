<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Los servicios de la agenda (0.89.0). Quedan apagados y sin precio: nadie los puede agendar hasta que el negocio los revise y los
 * prenda.
 *
 * @extends RecordsPart<BookingService>
 */
final class ServicesPart extends RecordsPart
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function key(): string
    {
        return 'services';
    }

    public function module(): string
    {
        return 'bookings';
    }

    protected function wanted(KitRun $run): array
    {
        return array_map(fn (array $s): array => [
            'item' => self::slug($s['name']), 'title' => $s['name'], 'names' => [KitText::name($s['name'])], 'needs' => [],
            'detail' => self::detail(['' => $s['description'], __('kits.detail.duration') => (string) __('kits.detail.minutes', ['n' => $s['duration_min']]),
                __('kits.detail.place') => (string) __('kits.detail.places.'.$s['location']), __('kits.detail.offer_when') => $s['offer_when']]),
            'data' => $s,
        ], $run->kit->services);
    }

    protected function existing(KitRun $run): array
    {
        return array_values(BookingService::query()->orderBy('id')->get()->all());
    }

    protected function find(string $id): ?BookingService
    {
        return BookingService::query()->find($id);
    }

    protected function names(Model $model): array
    {
        return [KitText::name($model->name)];
    }

    protected function title(Model $model): string
    {
        return $model->name;
    }

    protected function content(Model $model): mixed
    {
        return $model->only(array_values(array_diff($model->getFillable(), ['workspace_id', 'slug'])));
    }

    protected function create(KitRun $run, array $data): BookingService
    {
        $service = BookingService::query()->create(['workspace_id' => $run->workspace->id, 'name' => $data['name'], 'slug' => BookingService::freeSlug((string) $data['name']),
            'description' => $data['description'], 'duration_min' => $data['duration_min'], 'location' => $data['location'], 'offer_when' => $data['offer_when'], 'active' => false]);
        $this->audit->handle('booking_service.created', $service, ['fields' => ['name', 'description', 'duration_min', 'location', 'offer_when', 'active']], $run->workspace->id, null, $run->userId);

        return $service;
    }

    protected function remove(KitRun $run, Model $model): bool
    {
        if (Appointment::query()->where('service_id', $model->id)->exists()) {
            return false;
        }
        $model->delete();
        $this->audit->handle('booking_service.deleted', $model, [], $run->workspace->id, null, $run->userId);

        return true;
    }
}
