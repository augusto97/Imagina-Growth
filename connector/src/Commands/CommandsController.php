<?php
/**
 * Endpoint REST firmado de comandos del hub (docs/api-connector.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Support\Json;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\RateLimit;

/**
 * `POST /wp-json/imagina-growth/v1/commands`: firma (±300 s; v2 con método, ruta, consulta y nonce, o v1 mientras el
 * hub la use), nonce de 10 minutos reservado de forma atómica e idempotencia por `request_id` durante 24 h (con un
 * «en curso» mientras se ejecuta).
 */
final class CommandsController {

	public const NAMESPACE_V1 = 'imagina-growth/v1';

	/**
	 * Comandos disponibles.
	 *
	 * @var array<string, class-string<Command>>
	 */
	private const COMMANDS = array(
		'site.diagnostics'          => Handlers\SiteDiagnostics::class,
		'catalog.resync'            => Handlers\CatalogResync::class,
		'backfill.start'            => Handlers\BackfillStart::class,
		'secret.rotate'             => Handlers\SecretRotate::class,
		// Fase 2.
		'coupon.create'             => Handlers\CouponCreate::class,
		'coupon.disable'            => Handlers\CouponDisable::class,
		'order.add_note'            => Handlers\OrderAddNote::class,
		'product.lookup'            => Handlers\ProductLookup::class,
		'order.status'              => Handlers\OrderStatus::class,
		'order.create_payment_link' => Handlers\OrderCreatePaymentLink::class,
		// Fase 3.
		'review.publish'            => Handlers\ReviewPublish::class,
		'review.reply'              => Handlers\ReviewReply::class,
		'review.unpublish'          => Handlers\ReviewUnpublish::class,
		'customer.set_tier'         => Handlers\CustomerSetTier::class,
		// Hub 0.32.0 (plugin 0.1.11): «Confirmar pago» desde el chat.
		'order.mark_paid'           => Handlers\OrderMarkPaid::class,
		// Hub 0.45.0 (plugin 0.1.15): al borrar a una persona en el hub.
		'privacy.erase_local'       => Handlers\PrivacyEraseLocal::class,
		// Hub 0.48.0 (plugin 0.1.16): pedidos desde el chat, siempre después de que el cliente confirmó.
		'order.prepay_offer'        => Handlers\OrderPrepayOffer::class,
		'order.prepay_revert'       => Handlers\OrderPrepayRevert::class,
		'order.cancel'              => Handlers\OrderCancel::class,
		'order.update_address'      => Handlers\OrderUpdateAddress::class,
		// Hub 0.56.0 (plugin 0.1.19): preguntas frecuentes de la ficha, tomadas de los chats.
		'product.qa.set'            => Handlers\ProductQaSet::class,
		// Hub 0.75.0 (plugin 0.1.25): el dueño cambió los ajustes de pedidos en el panel.
		'config.refresh'            => Handlers\ConfigRefresh::class,
		// Hub 0.80.0: las tarifas de envío para el enlace de pago del chat.
		'shipping.quote'            => Handlers\ShippingQuote::class,
		// Hub 0.84.0 (plugin 0.1.30): volver a enviar, desde el panel, lo que no se pudo enviar.
		'outbox.retry'              => Handlers\OutboxRetry::class,
	);

	/**
	 * Registra la ruta.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/commands',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => '__return_true', // La firma HMAC se verifica en handle(): no hay usuario de WordPress.
			)
		);
	}

	/**
	 * Atiende un comando.
	 *
	 * @param \WP_REST_Request $request Petición.
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$body = (string) $request->get_body();
		if ( ! Connection::is_connected() ) {
			return self::error( 'not_connected', 'El sitio no está conectado', 403 );
		}
		$signature = (string) $request->get_header( 'x-igr-signature' );
		$secrets   = Connection::valid_secrets();
		$verified  = '' === $signature ? null : Hmac::verify_request( $signature, $request->get_method(), self::targets(), $body, $secrets, Connection::accepts_v1() );
		if ( null === $verified ) {
			return self::error( 'signature', 'Firma inválida o fuera de la ventana de tiempo', 401 );
		}
		$data = Json::decode( $body );
		if ( null === $data || ! isset( $data['command'], $data['request_id'], $data['nonce'] ) || ! is_string( $data['command'] ) || ! is_string( $data['request_id'] ) || ! is_string( $data['nonce'] ) ) {
			return self::error( 'bad_request', 'Faltan command, request_id o nonce', 400 );
		}
		if ( strlen( $data['request_id'] ) > 64 || strlen( $data['nonce'] ) < 8 || strlen( $data['nonce'] ) > 128 ) {
			return self::error( 'bad_request', 'request_id o nonce con formato inválido', 400 );
		}

		// Idempotencia: la misma request_id devuelve la misma respuesta sin ejecutar otra vez.
		$cached = get_transient( self::request_key( $data['request_id'] ) );
		if ( is_array( $cached ) && isset( $cached['status'], $cached['body'] ) ) {
			return new \WP_REST_Response( $cached['body'], (int) $cached['status'] );
		}

		// Repetición: un nonce ya visto en los últimos 10 minutos se rechaza (el del cuerpo y, en v2, el de la firma;
		// el hub manda el mismo en los dos). Se reserva de forma atómica (G10): de dos copias que llegan a la vez,
		// solo una pasa.
		$nonces = array_unique( array_filter( array( $data['nonce'], (string) ( $verified['nonce'] ?? '' ) ) ) );
		foreach ( $nonces as $nonce ) {
			if ( ! RateLimit::lock( 'cmd-nonce|' . $nonce, 10 * MINUTE_IN_SECONDS ) ) {
				return self::error( 'replay', 'Nonce repetido', 409 );
			}
		}

		// El mismo `request_id` con otro nonce mientras el primero todavía corre: espera a que termine (G10).
		$running = 'cmd-run|' . $data['request_id'];
		if ( ! RateLimit::lock( $running, 5 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'in_progress', 'Ese comando ya se está ejecutando', 409 );
		}
		try {
			return self::run( $data, $secrets[ $verified['secret'] ] ?? '' );
		} finally {
			RateLimit::unlock( $running );
		}
	}

	/**
	 * Ejecuta el comando (con la firma, el nonce y el «en curso» ya revisados) y guarda la respuesta 24 h.
	 *
	 * @param array<string, mixed> $data   Cuerpo.
	 * @param string               $secret Secreto que firmó.
	 */
	private static function run( array $data, string $secret ): \WP_REST_Response {
		$cached = get_transient( self::request_key( $data['request_id'] ) );
		if ( is_array( $cached ) && isset( $cached['status'], $cached['body'] ) ) {
			return new \WP_REST_Response( $cached['body'], (int) $cached['status'] );
		}
		$class = self::COMMANDS[ $data['command'] ] ?? null;
		if ( null === $class ) {
			$response = self::error( 'unknown_command', 'Comando desconocido: ' . sanitize_text_field( $data['command'] ), 404 );
		} elseif ( CommandPolicy::is_disabled( $data['command'] ) ) {
			// El dueño del sitio lo apagó (`IGR_DISABLED_COMMANDS`, G5): no se ejecuta aunque la firma sea buena.
			Logger::warning(
				'El hub pidió un comando apagado en este sitio',
				array(
					'command'    => $data['command'],
					'request_id' => $data['request_id'],
				)
			);
			$response = self::error( 'command_disabled', 'Este sitio apagó el comando ' . $data['command'], 403 );
		} else {
			// Cada nota de pedido que deja el comando guarda su `request_id` (G5): se puede cruzar con el hub.
			add_action( 'woocommerce_order_note_added', array( self::class, 'tag_note' ), 10, 1 );
			try {
				CommandContext::set( $data['request_id'], $data['command'], $secret );
				$args     = is_array( $data['args'] ?? null ) ? $data['args'] : array();
				$result   = ( new $class() )->handle( $args );
				$response = new \WP_REST_Response(
					array(
						'ok'   => true,
						'data' => Json::obj( $result ),
					),
					200
				);
			} catch ( CommandError $e ) {
				$response = self::error( $e->error_code, $e->getMessage(), $e->status );
			} catch ( \Throwable $e ) {
				Logger::error( 'Error al ejecutar el comando ' . $data['command'] . ': ' . $e->getMessage() );
				$response = self::error( 'internal', 'Error interno al ejecutar el comando', 500 );
			} finally {
				CommandContext::clear();
				remove_action( 'woocommerce_order_note_added', array( self::class, 'tag_note' ), 10 );
			}
		}
		set_transient(
			self::request_key( $data['request_id'] ),
			array(
				'status' => $response->get_status(),
				'body'   => $response->get_data(),
			),
			DAY_IN_SECONDS
		);
		return $response;
	}

	/**
	 * Marca la nota de pedido que acaba de dejar un comando con su `request_id` (meta del comentario `igr_request_id`).
	 *
	 * @param int|string $comment_id ID de la nota.
	 */
	public static function tag_note( $comment_id ): void {
		$request_id = CommandContext::request_id();
		if ( '' !== $request_id && (int) $comment_id > 0 ) {
			add_comment_meta( (int) $comment_id, 'igr_request_id', sanitize_text_field( $request_id ), true );
		}
	}

	/**
	 * Respuesta de error.
	 *
	 * @param string $code    Código.
	 * @param string $message Mensaje.
	 * @param int    $status  HTTP.
	 */
	private static function error( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'    => false,
				'error' => array(
					'code'    => $code,
					'message' => $message,
				),
			),
			$status
		);
	}

	/**
	 * Destinos con los que el hub pudo llamar al endpoint, para verificar la firma v2: el que llegó en `REQUEST_URI`
	 * y el de `rest_url()` (el que el plugin informó al conectar; sirve también si un proxy reescribe la ruta).
	 *
	 * @return list<string>
	 */
	public static function targets(): array {
		$targets = array();
		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) && '' !== $_SERVER['REQUEST_URI'] ) {
			// Sin sanitizar a propósito: se compara byte a byte con lo que firmó el hub, nunca se imprime ni se guarda.
			$targets[] = wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$targets[] = rest_url( self::NAMESPACE_V1 . '/commands' );
		return array_values( array_unique( $targets ) );
	}

	/**
	 * Clave del transient de idempotencia.
	 *
	 * @param string $request_id ID de la petición.
	 */
	private static function request_key( string $request_id ): string {
		return 'igr_cmd_r_' . substr( hash( 'sha256', $request_id ), 0, 32 );
	}
}
