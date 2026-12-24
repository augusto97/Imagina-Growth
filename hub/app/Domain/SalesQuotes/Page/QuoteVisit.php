<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamBrowser;
use App\Support\Net\BotSignals;
use App\Support\Net\FormStamp;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Si de verdad la abrió el cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.4). «Ana abrió tu cotización» solo sirve si es cierto, y la
 * dirección la visitan muchos que no son Ana: WhatsApp arma la vista previa apenas se manda, los correos y los antivirus la abren para
 * revisarla (algunos con un navegador de verdad) y alguien del equipo mira cómo quedó.
 *
 * Por eso **pedir la página nunca cuenta**. Cuenta lo que avisa la página ya abierta, cuando lleva un momento a la vista y alguien la toca,
 * mueve el ratón o usa el teclado; en un celular basta con que la tenga unos segundos en la pantalla. Y no cuenta si el navegador lo maneja
 * un programa, si el aviso viene de otro sitio o si es de alguien del equipo. Sin JavaScript no hay cómo saberlo: ahí lo que cuenta es lo
 * que la persona haga (aceptar, preguntar, decir que no).
 */
final class QuoteVisit
{
    /** Este navegador es del equipo, aunque ya no tenga la sesión abierta. Cifrada, y solo para las páginas públicas. */
    private const COOKIE = 'igr_equipo';

    private const COOKIE_DAYS = 180;

    /** Cuánto sirve el enlace con el que el equipo la mira. */
    private const TEAM_MINUTES = 10;

    /** Lo que solo hace una persona. Bajar por la página no: también lo hace un programa que la revisa. */
    private const GESTURES = ['toque', 'raton', 'tecla'];

    /** Segundos en la pantalla de un celular sin tocarla: está leyendo. */
    private const READING = 6;

    /** Segundos desde que se pintó la página: antes, nadie ha leído nada. */
    private const GLANCE = 1;

    public function isPerson(Request $request, Workspace $ws, SalesQuote $q): bool
    {
        $age = FormStamp::age('sales-quote:'.$q->id, $request->input('_t'));
        $how = $request->input('como');
        $touch = in_array($how, self::GESTURES, true);
        $reading = $how === 'lectura' && $request->input('celular') === '1' && $age >= self::READING;

        return $age !== null && $age >= self::GLANCE && ($touch || $reading)
            && $request->input('robot') !== '1' && ! BotSignals::automated($request) && self::fromThePage($request) && ! $this->fromTeam($request, $ws);
    }

    /** Alguien que trabaja en el negocio: con el panel abierto en ese navegador, o que ya la miró antes con su sesión. */
    public function fromTeam(Request $request, Workspace $ws): bool
    {
        return $this->marked($request, $ws) || $this->signed($request, $ws) || TeamBrowser::belongs($request, $ws);
    }

    /**
     * El enlace para que el equipo la mire como el cliente. En el dominio propio del negocio no se ve la sesión del panel: esto deja dicho que
     * ese navegador es del equipo. Dura unos minutos y la página lo quita de la dirección, para que nadie se lo mande a un cliente.
     */
    public static function teamUrl(Workspace $ws, SalesQuote $q): string
    {
        $until = now()->addMinutes(self::TEAM_MINUTES)->getTimestamp();

        return QuoteLink::url($ws, $q).'?equipo='.$until.'.'.self::sign($ws, $until);
    }

    /** Llegó con el enlace del equipo: la página vuelve a su dirección de siempre. */
    public function signed(Request $request, Workspace $ws): bool
    {
        $value = $request->query('equipo');
        if (! is_string($value) || preg_match('/^(\d{10,11})\.([a-f0-9]{32})$/', $value, $m) !== 1) {
            return false;
        }

        return (int) $m[1] >= now()->getTimestamp() && hash_equals(self::sign($ws, (int) $m[1]), $m[2]);
    }

    /** Para que ese navegador siga sin contar cuando cierre la sesión. */
    public function cookie(Request $request, Workspace $ws): Cookie
    {
        return new Cookie(self::COOKIE, Crypt::encryptString($ws->id), now()->addDays(self::COOKIE_DAYS), '/p', secure: $request->isSecure(), httpOnly: true, sameSite: Cookie::SAMESITE_LAX);
    }

    public function marked(Request $request, Workspace $ws): bool
    {
        $value = $request->cookies->get(self::COOKIE);
        if (! is_string($value) || $value === '') {
            return false;
        }
        try {
            return hash_equals($ws->id, Crypt::decryptString($value));
        } catch (DecryptException) {
            return false;
        }
    }

    /** El aviso salió de la propia página: un navegador de verdad lo dice y no lo puede cambiar otro sitio. */
    private static function fromThePage(Request $request): bool
    {
        $site = $request->header('Sec-Fetch-Site');
        $origin = $request->header('Origin');
        $purpose = strtolower($request->header('Sec-Purpose').$request->header('Purpose').$request->header('X-Purpose').$request->header('X-Moz'));

        return ($site === null || $site === 'same-origin') && ($origin === null || parse_url($origin, PHP_URL_HOST) === $request->getHost())
            && ! str_contains($purpose, 'prefetch') && ! str_contains($purpose, 'prerender') && ! str_contains($purpose, 'preview');
    }

    private static function sign(Workspace $ws, int $until): string
    {
        return substr(hash_hmac('sha256', 'igr-quote-team|'.$ws->id.'|'.$until, (string) config('app.key')), 0, 32);
    }
}
