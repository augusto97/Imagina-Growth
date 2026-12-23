<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Jobs\EnterFlowJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Nadie se queda sin entrar a una automatización sin que se sepa (0.84.0). El candado que impide entrar dos veces duraba 10 s y solo se
 * esperaba 5: con el de un proceso que murió a medias, la persona no entraba y no quedaba rastro.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
    FakeMessageDispatcher::install();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->flow = ($this->in)(fn (): Flow => app(CreateFlowFromLibrary::class)->handle('welcome', true)['flow']);
});

afterEach(fn () => Sleep::fake(false));

function entryLock(Flow $flow, Contact $contact): string
{
    return 'flowenter:'.$flow->id.':'.$contact->id;
}

it('espera a que venza el candado de un proceso que murió, y la persona entra', function () {
    Sleep::fake(syncWithCarbon: true);
    expect(Cache::lock(entryLock($this->flow, $this->contact), 10)->get())->toBeTrue();

    $run = ($this->in)(fn () => app(EnterFlow::class)->handle($this->flow, $this->contact->id, 'event:1', ['trigger' => 'contact.subscribed', 'props' => []]));

    expect($run)->toBeInstanceOf(FlowRun::class);
});

it('si no se puede tomar, el error sale y el trabajo de la cola lo vuelve a intentar', function () {
    Sleep::fake(syncWithCarbon: true);
    Cache::lock(entryLock($this->flow, $this->contact), 600)->get();
    $job = new EnterFlowJob($this->ws->id, $this->flow->id, $this->contact->id, 'contact.subscribed', 'evt-1', []);

    expect(fn () => ($this->in)(fn () => $job->handle(app(EnterFlow::class))))->toThrow(LockTimeoutException::class)
        ->and($job->tries)->toBe(3)->and($job->backoff)->toBe([5, 30])
        ->and(($this->in)(fn () => FlowRun::query()->count()))->toBe(0);
});

it('al meter a varias personas a mano, una que falla no deja afuera a las demás', function () {
    Sleep::fake(syncWithCarbon: true);
    $other = $this->flowContact('otra@example.test', '+573001112233');
    Cache::lock(entryLock($this->flow, $this->contact), 600)->get();

    $entered = ($this->in)(fn () => app(EnrollContacts::class)->handle($this->flow, [$this->contact->id, $other->id]));

    expect($entered)->toBe(1)
        ->and(($this->in)(fn () => FlowRun::query()->pluck('contact_id')->all()))->toBe([$other->id]);
});
