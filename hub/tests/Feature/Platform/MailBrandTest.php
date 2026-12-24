<?php

use App\Domain\Agency\Models\AccountBranding;
use App\Domain\Billing\Mail\PlatformAlertMail;
use App\Domain\Notices\Mail\TeamNoticeMail;
use App\Domain\Platform\Branding\MailBrand;
use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Data\BrandingData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Notifications\ConfirmEmailChange;
use App\Domain\Workspaces\Notifications\ResetPasswordNotification;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Agency\AgencyWorld;

/*
 * La marca de los correos de la plataforma (0.87.0): arriba, en el botón y en el pie va la de la agencia si el negocio es suyo y, si no,
 * la de Plataforma → Marca. Antes todos decían el nombre con el que se instaló la app.
 */

beforeEach(function () {
    config(['app.name' => 'Laravel']);
    app(PlatformBrandStore::class)->forget();
    $this->w = AgencyWorld::make($this);
    $this->brand = fn () => app()->make(Branding::class)->for($this->w->a);
});

/** Lo que se ve y lo que lleva el correo, sin espacios de más. */
function mailText(string $html): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('~<style.*?</style>~s', '', $html)))));
}

it('los correos de un cliente de una agencia con marca blanca llevan solo la marca de la agencia', function () {
    $this->useIngestInfrastructure();
    AccountBranding::query()->create(['account_id' => $this->w->agency->id, 'brand_name' => 'Faro & Co', 'primary_color' => '#0F766E', 'support_email' => 'soporte@faro.test', 'white_label' => true]);
    $brand = ($this->brand)();
    $report = app(WeeklyReport::class);
    $mails = [
        'aviso' => new TeamNoticeMail('Pinturas La 14', 'Nueva cita', 'Mañana a las 9:00', 'https://panel.test/w/1', $brand),
        'sitio' => new SiteAlertMail('Pinturas La 14', 'coupon_cap', 'pinturas.test', 'Muchos cupones', ['widget' => 'Bienvenida', 'cap' => 20, 'count' => 20], $brand, 'https://panel.test/w/1'),
        'invitación' => new InvitationMail($this->w->a, $this->w->owner, 'token-1', WorkspaceRole::Agent),
        'informe' => new WeeklyReportMail($report->facts($this->w->a, WeeklyReport::lastWeekStart($this->w->a)), 'Carla Cliente', $brand),
    ];
    foreach ($mails as $name => $mail) {
        $html = $mail->render();
        expect(str_contains($html, 'Imagina Growth') || str_contains($html, 'Laravel'))->toBeFalse($name)->and($html)->toContain('background-color: #0F766E')
            ->and(mailText($html))->toStartWith('Faro & Co')->toEndWith('Faro & Co · soporte@faro.test')
            ->and($mail->envelope()->subject)->not->toContain('Imagina Growth');
    }
    expect($mails['invitación']->envelope()->subject)->toBe('Ana Agencia te invitó a Pinturas La 14 en Faro & Co');
});

it('el logo de la agencia va arriba y, sin marca blanca, el pie dice con qué plataforma', function () {
    Storage::fake('public');
    Storage::disk('public')->put('branding/logo.png', 'x');
    AccountBranding::query()->create(['account_id' => $this->w->agency->id, 'brand_name' => 'Faro', 'logo_path' => 'branding/logo.png', 'white_label' => false]);
    $html = (new TeamNoticeMail('Pinturas La 14', 'Nueva cita', null, 'https://panel.test/w/1', ($this->brand)()))->render();
    expect($html)->toMatch('~<img src="https?://[^"]+/branding/logo\.png" alt="Faro"~')->and(mailText($html))->toEndWith('Faro · con Imagina Growth');
});

it('sin agencia llevan la marca de la plataforma, también con otro nombre, y las notificaciones de la cuenta', function () {
    $user = $this->w->clientOwnerA;
    $mails = fn (): array => [
        (new TeamNoticeMail('Pinturas La 14', 'Nueva cita', null, 'https://panel.test/w/1', ($this->brand)()))->render(),
        (new PlatformAlertMail('backups', false, 'Sin copias', 'La última falló'))->render(),
        (string) (new SecurityNotice('password_changed', ['device' => 'Chrome']))->toMail($user)->render(),
        (string) (new ConfirmEmailChange('token-1'))->toMail($user)->render(),
        (string) (new ResetPasswordNotification('token-1'))->toMail($user)->render(),
    ];
    foreach ($mails() as $html) {
        expect($html)->not->toContain('Laravel')->and(mailText($html))->toStartWith('Imagina Growth')->toEndWith('Imagina Growth');
    }

    app(PlatformBrandStore::class)->save(['name' => 'Brújula', 'primary_color' => '#B91C1C'], null);
    app()->forgetScopedInstances();
    foreach ($mails() as $html) {
        expect($html)->not->toContain('Imagina Growth')->not->toContain('Laravel')->toContain('background-color: #')
            ->and(mailText($html))->toStartWith('Brújula')->toEndWith('Brújula');
    }
    expect((new SecurityNotice('password_changed'))->toMail($user)->subject)->toBe('Cambiaste la contraseña de Brújula');
});

it('un logo SVG no va en el correo, un color muy claro no deja el botón sin contraste y un nombre raro no rompe el HTML', function () {
    $of = fn (array $with) => new BrandingData(...array_replace(['name' => 'Faro', 'logoUrl' => null, 'primaryColor' => '#0F766E', 'senderName' => 'Faro', 'senderEmail' => 'hola@faro.test',
        'supportEmail' => null, 'panelUrl' => null, 'whiteLabel' => true, 'fromAgency' => true], $with));
    expect(MailBrand::for($of(['logoUrl' => 'https://faro.test/logo.svg']))->logoUrl)->toBeNull()
        ->and(MailBrand::for($of(['logoUrl' => 'https://faro.test/logo.PNG']))->logoUrl)->toBe('https://faro.test/logo.PNG')
        ->and(MailBrand::for($of(['logoUrl' => 'javascript:alert(1)//.png']))->logoUrl)->toBeNull()
        ->and(MailBrand::for($of(['primaryColor' => '#FFFF00']))->color)->not->toBe('#FFFF00')
        ->and(MailBrand::for($of(['name' => '  ']))->name)->toBe('Imagina Growth');
    $html = (new TeamNoticeMail('Tienda', 'Aviso', null, 'https://panel.test', $of(['name' => '<b onclick=1>Faro</b>'])))->render();
    expect($html)->not->toContain('<b onclick')->toContain('&lt;b onclick=1&gt;');
});

it('un informe que quedó en la cola antes de esta versión sale sin tropezar', function () {
    $this->useIngestInfrastructure();
    $mail = new WeeklyReportMail(app(WeeklyReport::class)->facts($this->w->a, WeeklyReport::lastWeekStart($this->w->a)), 'Carla');
    $old = (new ReflectionClass(WeeklyReportMail::class))->newInstanceWithoutConstructor();
    $old->facts = $mail->facts;
    $old->recipientName = 'Carla';
    expect($old->envelope()->subject)->toContain('Pinturas La 14')->and(mailText($old->render()))->toStartWith('Imagina Growth');
});

it('ninguna vista de correo olvida la marca', function () {
    $views = collect(File::allFiles(resource_path('views')))->filter(fn ($f) => str_ends_with($f->getFilename(), '.blade.php') && ! str_contains($f->getRelativePathname(), 'vendor/'))
        ->filter(fn ($f) => str_contains($f->getContents(), '<x-mail::message'));
    expect($views->count())->toBeGreaterThan(10);
    foreach ($views as $view) {
        expect(str_contains($view->getContents(), '<x-mail::message :brand="$brand ?? null">'))->toBeTrue($view->getRelativePathname());
    }
});
