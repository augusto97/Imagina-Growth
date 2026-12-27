<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ConversationWindow;

/**
 * Por qué no salió un mensaje del chat, en palabras de quien atiende y con qué hacer (0.84.0). Meta contesta en inglés y con
 * códigos («(#131026) Message undeliverable»); lo que ya escribimos nosotros se deja como está. El texto del proveedor queda en
 * `detail`, para quien da soporte. Los códigos salen de
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes y de
 * https://developers.facebook.com/docs/graph-api/guides/error-handling
 *
 * `retry` dice si sirve volver a enviarlo (`RetryInboxMessage`) y `fix`, la salida cuando no: `template` (una plantilla), `edit`
 * (cambiar el texto), `connection` (Conexiones) u `other_assistant` (los pasos para que los chats vuelvan, 0.87.0).
 */
final class DeliveryProblem
{
    /** Volver a mandar lo mismo daría lo mismo. */
    private const USELESS = ['too_long', 'empty', 'media_not_supported', 'tag_not_supported', 'channel_no_marketing', 'unofficial_marketing',
        '131021', '131030', '131047', '131049', '131050', '131051', '130472', '130497', '132000', '132001', '132005', '132007', '132012', '132015', '132016', '132068',
        OtherAssistant::ERROR_CODE];

    /** Lo que sale solo y las preguntas de una acción del chat (`EndChatTask`): no se repiten a mano. */
    private const OWN_WAY = [AutoReply::KEY_PREFIX, 'ct:'];

    /**
     * @param  string|null  $window  cómo está la ventana del chat (`ConversationWindow`): con ella cerrada solo sale una plantilla
     * @return array{text: string, detail: string|null, retry: bool, fix: 'template'|'edit'|'connection'|'other_assistant'|null}
     */
    public static function of(Message $message, ?ChannelAccount $account = null, ?string $window = null): array
    {
        $code = (string) $message->error_code;
        $reason = trim((string) $message->failed_reason);
        $fault = $code !== '' ? ChannelFault::fromCode((string) $message->provider, $code) : null;
        $policy = in_array($message->status, ['denied', 'skipped'], true) ? (string) $message->policy_reason : '';
        $soft = $message->status === 'bounced' && (((array) $message->payload)['bounce'] ?? null) === 'soft'; // de paso: la dirección sí existe
        [$text, $detail] = match (true) {
            $policy === PolicyDecision::TEAM_FIRST => [(string) __('Alguien de tu equipo se encargó del chat antes de que saliera.'), null],
            $policy !== '' => [InboxController::denied($policy, $message->channel), null],
            $fault !== null => [$account !== null ? ChannelFault::message($account, $fault) : (string) __('La conexión de este canal tiene un problema. Revísala en Conexiones.'), $reason],
            $code === 'driver_error' => [(string) __('Tuvimos una falla al enviarlo. Vuelve a enviarlo.'), $reason],
            // Lo que escribimos nosotros (`too_long`, `channel_unavailable`, los de Imagina Whats…) ya está en palabras.
            $reason !== '' && ($code === MetaSocialDriver::THREAD_CONTROLLED_SUBCODE || preg_match('/^[a-z][a-z0-9_.-]*$/i', $code) === 1) => [$reason, null],
            $message->channel->isSocial() => [self::social($code), $reason],
            $message->channel === Channel::Email => [$message->status === 'bounced'
                ? ($soft ? (string) __('El correo volvió: el buzón de esa persona está lleno o no contesta por ahora. Vuelve a enviarlo más tarde.')
                    : (string) __('El correo volvió: esa dirección no recibe mensajes. Revisa que esté bien escrita.'))
                : (string) __('No se pudo enviar el correo. Vuelve a enviarlo; si pasa otra vez, revisa tu correo en Conexiones.'), $reason],
            default => [self::whatsApp($code), $reason],
        };
        $closed = $window === ConversationWindow::CLOSED && ! is_array(((array) $message->payload)['wa'] ?? null);

        return [
            'text' => $text,
            'detail' => $detail !== null && $detail !== '' ? $detail : null,
            'retry' => ! $closed && ($message->status !== 'bounced' || $soft) && $policy !== PolicyDecision::TEAM_FIRST && ! in_array($code, self::USELESS, true) && self::byHand($message),
            'fix' => match (true) {
                $code === OtherAssistant::ERROR_CODE || $policy === PolicyDecision::OTHER_ASSISTANT => 'other_assistant',
                $message->channel === Channel::WhatsApp && ($closed || $code === '131047' || $policy === PolicyDecision::OUTSIDE_24H_WINDOW) => 'template',
                in_array($code, ['too_long', 'empty'], true) => 'edit',
                $fault !== null || $code === '131037' || $code === PolicyDecision::CHANNEL_UNAVAILABLE || in_array($policy, [PolicyDecision::CHANNEL_UNAVAILABLE, PolicyDecision::EMAIL_NO_SENDER], true) => 'connection',
                default => null,
            },
        ];
    }

    /** ¿Lo puede volver a enviar una persona? */
    public static function byHand(Message $message): bool
    {
        foreach (self::OWN_WAY as $prefix) {
            if (str_starts_with((string) $message->idempotency_key, $prefix)) {
                return false;
            }
        }

        return true;
    }

    private static function whatsApp(string $code): string
    {
        return (string) match ($code) {
            '131026' => __('WhatsApp no pudo entregarlo: puede que ese número no tenga WhatsApp, que use una versión vieja o que no haya aceptado sus condiciones. Revisa el número.'),
            '131047' => __('Pasaron más de 24 horas desde su último mensaje: WhatsApp solo deja enviarle una plantilla aprobada.'),
            '131051' => __('WhatsApp no acepta ese tipo de mensaje.'),
            OtherAssistant::ERROR_CODE => __('Meta no lo dejó salir porque otro asistente tiene este chat.'),
            '131052', '131053' => __('WhatsApp no pudo abrir el archivo. Vuelve a enviarlo; si pasa otra vez, prueba con otro formato (la foto en JPG o el documento en PDF).'),
            '131056', '130429', '80007', '4', '429' => __('Salieron muchos mensajes seguidos y WhatsApp frenó este. Espera un minuto y vuelve a enviarlo.'),
            '1', '2', '131000', '131016', '131057', '500', '502', '503', '504' => __('WhatsApp tuvo una falla y no lo entregó. Vuelve a enviarlo en un momento.'),
            '131021' => __('Ese es tu mismo número: WhatsApp no deja escribirse a uno mismo.'),
            '131030' => __('Tu número es de prueba en Meta y solo les puede escribir a los teléfonos que agregaste allá.'),
            '131037' => __('Meta todavía no aprueba el nombre de tu número. Revísalo en el Administrador de WhatsApp.'),
            '130497' => __('Meta no deja que tu negocio les escriba a personas de ese país.'),
            '130472' => __('Meta no le entregó este mensaje: a esa persona solo le llega si te escribe primero.'),
            '131049' => __('Meta no se lo entregó porque ya recibió varias promociones de otros negocios. Espera un día.'),
            '131050' => __('Esta persona detuvo en WhatsApp las promociones de tu negocio.'),
            '132000', '132012' => __('Los datos de la plantilla no cuadran con los que aprobó Meta. Revísala en Plantillas.'),
            '132001' => __('Esa plantilla no está aprobada en este número o en ese idioma. Elige otra.'),
            '132005' => __('Con esos datos la plantilla quedó muy larga. Usa textos más cortos.'),
            '132007' => __('El texto de la plantilla no cumple las reglas de Meta. Revísala en Plantillas.'),
            '132015', '132016' => __('Meta detuvo esa plantilla porque varias personas la marcaron como spam. Elige otra.'),
            '132068' => __('Meta bloqueó ese formulario de WhatsApp. Revísalo en Formularios.'),
            '132069' => __('Meta frenó por un rato ese formulario de WhatsApp. Vuelve a enviarlo más tarde.'),
            default => __('WhatsApp no aceptó este mensaje. Vuelve a enviarlo; si pasa otra vez, revisa el texto y el número.'),
        };
    }

    /** Messenger e Instagram: 10 y 200 con subcódigo son de la persona (pasó el tiempo, bloqueó la cuenta). */
    private static function social(string $code): string
    {
        return (string) match ($code) {
            '551' => __('Esta persona no puede recibir mensajes ahora: pudo bloquear tu cuenta o cerrar la suya.'),
            '10', '200' => __('Meta no dejó enviarlo: pasó el tiempo para responderle o te bloqueó. Podrás escribirle cuando vuelva a hacerlo.'),
            '4', '17', '32', '341', '613', '429', '80001', '80002', '80006' => __('Salieron muchos mensajes seguidos y Meta frenó este. Espera un minuto y vuelve a enviarlo.'),
            '1', '2', '1200', '500', '502', '503', '504' => __('Meta tuvo una falla y no lo entregó. Vuelve a enviarlo en un momento.'),
            default => __('Meta no aceptó este mensaje. Vuelve a enviarlo; si pasa otra vez, revisa el texto y el archivo.'),
        };
    }
}
