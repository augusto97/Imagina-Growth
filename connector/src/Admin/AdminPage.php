<?php
/**
 * Página de administración de la Fase 0 (renderizada en el servidor).
 *
 * La interfaz React de `admin-app/` (connector/CLAUDE.md §12) la reemplaza más adelante: toda la
 * lógica vive en clases de dominio (ConnectionManager, Runner, Outbox, Diagnostics) y aquí solo
 * se pinta y se despachan acciones, así que la UI nueva solo tendrá que llamar a esas clases
 * por REST.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Admin;

use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Collectors\Forms\FormCollector;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\ConnectionManager;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Consent\Banners;
use ImaginaGrowth\Connector\Consent\ConsentState;
use ImaginaGrowth\Connector\Diagnostics;
use ImaginaGrowth\Connector\Onsite\BrowserPush;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Privacy\PrivacyTools;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Support\Woo;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Menú «Imagina Growth» con las pestañas Estado, Diagnóstico y Avanzado.
 */
final class AdminPage {

	public const SLUG       = 'imagina-growth';
	public const CAPABILITY = 'manage_options';

	/**
	 * Registra el menú y las acciones.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'maybe_handle_return' ) );
		foreach ( array( 'connect', 'manual_code', 'disconnect', 'backfill', 'retry_dead', 'flush', 'settings', 'onsite', 'address' ) as $action ) {
			add_action( 'admin_post_igr_' . $action, array( self::class, 'action_' . $action ) );
		}
	}

	/**
	 * Menú.
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'Imagina Growth', 'imagina-growth' ),
			__( 'Imagina Growth', 'imagina-growth' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-chart-line',
			56
		);
	}

	/**
	 * Regreso del hub (`igr_code` + `igr_nonce`).
	 */
	public static function maybe_handle_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- El nonce propio del handshake se verifica en ConnectionManager.
		if ( ! isset( $_GET['page'], $_GET['igr_connect'], $_GET['igr_code'] ) || self::SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$code  = sanitize_text_field( wp_unslash( (string) $_GET['igr_code'] ) );
		$nonce = isset( $_GET['igr_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['igr_nonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$result = ConnectionManager::handle_return( $code, $nonce );
		self::redirect( is_wp_error( $result ) ? self::error_args( $result ) : array( 'igr_notice' => 'connected' ) );
	}

	/**
	 * Botón «Conectar»: redirige al hub.
	 */
	public static function action_connect(): void {
		self::guard( 'igr_connect' );
		wp_redirect( ConnectionManager::connect_url() ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Redirección al hub (dominio externo configurado).
		exit;
	}

	/**
	 * Conexión manual con código pegado.
	 */
	public static function action_manual_code(): void {
		self::guard( 'igr_manual_code' );
		$code   = isset( $_POST['igr_code'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['igr_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verifica el nonce.
		$result = ConnectionManager::exchange( $code );
		self::redirect( is_wp_error( $result ) ? self::error_args( $result ) : array( 'igr_notice' => 'connected' ) );
	}

	/**
	 * Desconectar.
	 */
	public static function action_disconnect(): void {
		self::guard( 'igr_disconnect' );
		ConnectionManager::disconnect( ! empty( $_POST['igr_wipe'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verifica el nonce.
		self::redirect( array( 'igr_notice' => 'disconnected' ) );
	}

	/**
	 * Iniciar o reiniciar la importación histórica.
	 */
	public static function action_backfill(): void {
		self::guard( 'igr_backfill' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() verifica el nonce.
		$from = isset( $_POST['igr_from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['igr_from'] ) ) : '';
		$mode = isset( $_POST['igr_mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['igr_mode'] ) ) : 'start';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( 'pause' === $mode || 'resume' === $mode ) {
			Runner::pause( 'pause' === $mode );
		} else {
			Runner::start( '' !== $from ? $from : null, true );
		}
		self::redirect( array( 'igr_notice' => 'backfill' ) );
	}

	/**
	 * Reintentar los eventos fallidos.
	 */
	public static function action_retry_dead(): void {
		self::guard( 'igr_retry_dead' );
		Outbox::retry_dead();
		Flusher::resume();
		Scheduler::async( Scheduler::FLUSH_NOW );
		self::redirect( array( 'igr_notice' => 'retry' ) );
	}

	/**
	 * Enviar ahora (encola el envío: nunca HTTP en la petición del admin).
	 */
	public static function action_flush(): void {
		self::guard( 'igr_flush' );
		Flusher::resume();
		Scheduler::async( Scheduler::FLUSH_NOW );
		self::redirect( array( 'igr_notice' => 'flush' ) );
	}

	/**
	 * Vuelve a preguntar al hub por la dirección (0.1.30): la persona cambió la respuesta y no quiere esperar la hora.
	 */
	public static function action_address(): void {
		self::guard( 'igr_address' );
		Scheduler::next( Scheduler::CONFIG, 0 ); // No `async`: ya hay una lectura diaria programada y no encolaría otra.
		self::redirect( array( 'igr_notice' => 'address' ) );
	}

	/**
	 * Guarda la pestaña «Datos».
	 */
	public static function action_settings(): void {
		self::guard( 'igr_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verificado en guard().
		$roles = isset( $_POST['igr_roles'] ) && is_array( $_POST['igr_roles'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['igr_roles'] ) ) : array();
		Settings::save(
			array(
				'tracker'        => ! empty( $_POST['igr_tracker'] ),
				'forms'          => ! empty( $_POST['igr_forms'] ),
				'wa_ref'         => ! empty( $_POST['igr_wa_ref'] ),
				'wa_numbers'     => isset( $_POST['igr_wa_numbers'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['igr_wa_numbers'] ) ) : '',
				'wa_format'      => isset( $_POST['igr_wa_format'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['igr_wa_format'] ) ) : '',
				'banner'         => ! empty( $_POST['igr_banner'] ),
				'cookie_domain'  => isset( $_POST['igr_cookie_domain'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['igr_cookie_domain'] ) ) : '',
				'excluded_roles' => empty( $_POST['igr_roles_custom'] ) ? null : $roles,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		wp_safe_redirect(
			add_query_arg(
				array(
					'tab'        => 'data',
					'igr_notice' => 'saved',
				),
				admin_url( 'admin.php?page=' . self::SLUG )
			)
		);
		exit;
	}

	/**
	 * Guarda la pestaña «En el sitio».
	 */
	public static function action_onsite(): void {
		self::guard( 'igr_onsite' );
		$changes = array();
		foreach ( array( 'bis', 'price_drop', 'points', 'rewards', 'wallet', 'top_banner', 'reco_product', 'reco_cart', 'points_checkout', 'affiliate_codes', 'product_qa', 'push' ) as $key ) {
			$changes[ $key ] = ! empty( $_POST[ 'igr_' . $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verificado en guard().
		}
		// 0.1.32: sin WooCommerce esta casilla no se muestra, así que guardar no la apaga.
		if ( Woo::active() ) {
			$changes['order_help'] = ! empty( $_POST['igr_order_help'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verificado en guard().
		}
		Settings::save( $changes );
		wp_safe_redirect(
			add_query_arg(
				array(
					'tab'        => 'onsite',
					'igr_notice' => 'saved',
				),
				admin_url( 'admin.php?page=' . self::SLUG )
			)
		);
		exit;
	}

	/**
	 * Pinta la página.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Solo lectura de la pestaña y avisos.
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'status';
		$notice = isset( $_GET['igr_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['igr_notice'] ) ) : '';
		// El texto del error nunca viaja en la URL (G17): `igr_error=1` solo dice que hay uno guardado para este usuario.
		$error = isset( $_GET['igr_error'] ) ? self::take_error() : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'status'      => __( 'Estado', 'imagina-growth' ),
			'data'        => __( 'Datos', 'imagina-growth' ),
			'onsite'      => __( 'En el sitio', 'imagina-growth' ),
			'diagnostics' => __( 'Diagnóstico', 'imagina-growth' ),
			'advanced'    => __( 'Avanzado', 'imagina-growth' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'status';
		}
		echo '<div class="wrap igr-admin"><h1>' . esc_html__( 'Imagina Growth', 'imagina-growth' ) . '</h1>';
		self::notices( $notice, $error );
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab %s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $key ) ),
				$key === $tab ? 'nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav><div style="max-width:960px;margin-top:16px">';
		if ( 'data' === $tab ) {
			self::render_data();
		} elseif ( 'onsite' === $tab ) {
			self::render_onsite();
		} elseif ( 'diagnostics' === $tab ) {
			self::render_diagnostics();
		} elseif ( 'advanced' === $tab ) {
			self::render_advanced();
		} else {
			self::render_status();
		}
		echo '</div></div>';
	}

	/**
	 * Pestaña Estado.
	 */
	private static function render_status(): void {
		if ( ! Connection::is_connected() ) {
			echo '<div class="card" style="max-width:none">';
			echo '<h2>' . esc_html__( 'Conecta tu sitio', 'imagina-growth' ) . '</h2>';
			echo '<p>' . esc_html__( 'Inicia sesión en Imagina Growth, elige el espacio de trabajo y vuelve aquí. Tarda menos de 2 minutos y no necesitas tocar código.', 'imagina-growth' ) . '</p>';
			self::form( 'igr_connect', '<button class="button button-primary button-hero">' . esc_html__( 'Conectar con Imagina Growth', 'imagina-growth' ) . '</button>' );
			echo '<hr><h3>' . esc_html__( '¿Tienes un código de conexión?', 'imagina-growth' ) . '</h3>';
			self::form(
				'igr_manual_code',
				'<input type="text" name="igr_code" placeholder="IGR-XXXX-XXXX-XXXX" class="regular-text" autocomplete="off" required> <button class="button">' . esc_html__( 'Conectar con el código', 'imagina-growth' ) . '</button>'
			);
			echo '</div>';
			return;
		}
		if ( Connection::is_copy() ) {
			self::render_copy();
			return;
		}
		$data      = Connection::data();
		$workspace = is_array( $data['workspace'] ?? null ) ? $data['workspace'] : array();
		$pending   = 'pending' === RemoteConfig::address()['status']; // El aviso de arriba pregunta por la dirección (AddressNotice).
		$stats     = Outbox::stats();
		$flush     = Flusher::status();
		$version   = UpdateNotice::state();
		echo '<table class="widefat striped"><tbody>';
		if ( $pending ) {
			self::row( __( 'Conexión', 'imagina-growth' ), '<span style="color:#996800">●</span> ' . esc_html__( 'En espera de tu respuesta: los datos se guardan aparte.', 'imagina-growth' ) );
		} else {
			self::row( __( 'Conexión', 'imagina-growth' ), '<span style="color:#008a20">●</span> ' . ( Woo::active() ? esc_html__( 'Conectado: los datos de tu tienda llegan a Imagina Growth', 'imagina-growth' ) : esc_html__( 'Conectado: los datos de tu sitio llegan a Imagina Growth', 'imagina-growth' ) ) );
		}
		self::row( __( 'Cuenta de Imagina Growth', 'imagina-growth' ), esc_html( (string) ( $workspace['name'] ?? '—' ) ) );
		self::row( __( 'Último envío', 'imagina-growth' ), esc_html( isset( $flush['last_success_at'] ) ? sprintf( /* translators: %s: tiempo, p. ej. «5 minutos». */ __( 'hace %s', 'imagina-growth' ), human_time_diff( (int) $flush['last_success_at'] ) ) : __( 'Todavía no', 'imagina-growth' ) ) );
		self::row( __( 'Datos esperando para enviarse', 'imagina-growth' ), esc_html( number_format_i18n( $stats['pending'] + $stats['sending'] ) ) . ' <span class="description">' . esc_html__( 'Salen solos cada minuto.', 'imagina-growth' ) . '</span>' );
		if ( $stats['dead'] > 0 ) {
			self::row( __( 'Datos que no se pudieron enviar', 'imagina-growth' ), esc_html( number_format_i18n( $stats['dead'] ) ) . ' <span class="description">' . esc_html__( 'Puedes reintentarlos en Diagnóstico.', 'imagina-growth' ) . '</span>' );
		}
		if ( ! empty( $flush['last_error'] ) ) {
			self::row( __( 'Aviso del último envío', 'imagina-growth' ), '<span style="color:#b32d2e">' . esc_html( Wording::error( (string) $flush['last_error'] ) ) . '</span> ' . esc_html( Wording::next_try( Flusher::next_try() ) ) );
		}
		self::row(
			__( 'Versión del plugin', 'imagina-growth' ),
			esc_html( IGR_VERSION ) . ' · ' . ( 'current' === $version['status']
				? esc_html__( 'al día', 'imagina-growth' )
				: sprintf( '<a href="%s">%s</a>', esc_url( $version['url'] ), esc_html( sprintf( /* translators: %s: versión nueva. */ __( 'descarga la %s', 'imagina-growth' ), $version['latest'] ) ) ) )
		);
		echo '</tbody></table>';
		if ( Wording::needs_reconnect( (string) ( $flush['last_error'] ?? '' ) ) ) {
			// Sin pasar por «Desconectar» (0.1.28): vuelve al mismo sitio en Imagina Growth y lo que estaba por enviarse no se pierde.
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Este sitio dejó de estar conectado y sus datos no están llegando. Lo pendiente se envía al volver a conectarlo.', 'imagina-growth' ) . '</p>';
			self::form( 'igr_connect', '<button class="button button-primary">' . esc_html__( 'Volver a conectar', 'imagina-growth' ) . '</button>' );
			echo '</div>';
		}

		$lag = Scheduler::lag_minutes();
		if ( $lag > 10 ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html(
				/* translators: %d: minutos de retraso. */
				sprintf( __( 'Las tareas programadas de WordPress van %d minutos atrasadas: la importación y el envío no avanzan solos.', 'imagina-growth' ), $lag )
			) . '</strong> ' . esc_html__( 'Usa «Importar y enviar ahora» (abajo) y pide a tu hosting que active las tareas programadas cada minuto (ver Diagnóstico).', 'imagina-growth' ) . '</p></div>';
		}

		$events = Outbox::last_24h_by_event();
		if ( array() !== $events ) {
			echo '<h2>' . ( Woo::active() ? esc_html__( 'Lo que pasó en tu tienda en las últimas 24 horas', 'imagina-growth' ) : esc_html__( 'Lo que pasó en tu sitio en las últimas 24 horas', 'imagina-growth' ) ) . '</h2><table class="widefat striped"><tbody>';
			foreach ( $events as $event => $count ) {
				self::row( Wording::event( (string) $event ), esc_html( number_format_i18n( $count ) ) );
			}
			echo '</tbody></table>';
		}
		self::render_backfill();
	}

	/**
	 * Pestaña Estado de una copia de prueba (0.1.30): qué es y cómo se corrige si no lo es.
	 */
	private static function render_copy(): void {
		$address = RemoteConfig::address();
		echo '<div class="card" style="max-width:none"><h2>' . esc_html__( 'Copia de prueba', 'imagina-growth' ) . '</h2><p>' . esc_html(
			sprintf(
				/* translators: %s: dirección del sitio real. */
				__( 'Esta es una copia de prueba de %s: aquí no se registra ni se envía nada, y los popups y el chat no aparecen. Los datos reales no se tocan.', 'imagina-growth' ),
				'' === $address['url'] ? __( 'tu sitio', 'imagina-growth' ) : AddressNotice::short( $address['url'] )
			)
		) . '</p>';
		if ( '' !== $address['answer_url'] ) {
			echo '<p>' . esc_html__( '¿No es una copia de prueba? Cambia la respuesta en Imagina Growth y vuelve a revisar aquí.', 'imagina-growth' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( $address['answer_url'] ) . '">' . esc_html__( 'Cambiar la respuesta', 'imagina-growth' ) . '</a></p>';
		}
		self::form( 'igr_address', '<button class="button">' . esc_html__( 'Volver a revisar', 'imagina-growth' ) . '</button>' );
		echo '<p class="description">' . esc_html__( 'Para hacer pruebas con datos aparte, desconéctala en Avanzado y conéctala como otro sitio.', 'imagina-growth' ) . '</p></div>';
	}

	/**
	 * Progreso de la importación.
	 */
	private static function render_backfill(): void {
		$state = Runner::state();
		echo '<h2>' . esc_html__( 'Importación histórica', 'imagina-growth' ) . '</h2>';
		if ( ! Woo::active() ) {
			// Un sitio corporativo, de servicios o una landing: no hay historial de tienda que traer.
			echo '<p>' . esc_html__( 'Tu sitio no tiene WooCommerce: del historial solo se traen los usuarios registrados. Las visitas, los formularios y los clics a WhatsApp se registran desde que conectaste el sitio.', 'imagina-growth' ) . '</p>';
		}
		self::render_sync_now();
		// El estado de la carga de la página: lo reemplaza el avance en vivo al usar el botón.
		echo '<div id="igr-backfill-static">';
		self::render_backfill_state( $state );
		echo '</div>';
	}

	/**
	 * Estado guardado de la importación.
	 *
	 * @param array<string, mixed> $state Estado de Runner.
	 */
	private static function render_backfill_state( array $state ): void {
		if ( array() === $state ) {
			echo '<p>' . esc_html__( 'Aún no se ha importado el historial.', 'imagina-growth' ) . '</p>';
			return;
		}
		$labels = array(
			'queued'    => __( 'En cola', 'imagina-growth' ),
			'running'   => __( 'Importando', 'imagina-growth' ),
			'paused'    => __( 'En pausa', 'imagina-growth' ),
			'completed' => __( 'Completada', 'imagina-growth' ),
			'failed'    => __( 'Con error', 'imagina-growth' ),
		);
		$names  = array(
			'products'      => __( 'Productos', 'imagina-growth' ),
			'categories'    => __( 'Categorías', 'imagina-growth' ),
			'customers'     => __( 'Clientes', 'imagina-growth' ),
			'orders'        => __( 'Pedidos', 'imagina-growth' ),
			'refunds'       => __( 'Reembolsos', 'imagina-growth' ),
			'reviews'       => __( 'Reseñas', 'imagina-growth' ),
			'subscriptions' => __( 'Suscripciones', 'imagina-growth' ),
		);
		/* translators: 1: estado, 2: fecha inicial. */
		echo '<p>' . esc_html( sprintf( __( '%1$s · desde %2$s', 'imagina-growth' ), $labels[ $state['status'] ] ?? $state['status'], $state['from'] ?? '—' ) ) . '</p>';
		echo '<table class="widefat striped"><tbody>';
		// Solo lo que este sitio importa: una importación de antes puede traer productos de un WooCommerce que se quitó.
		$entities = array_intersect_key( (array) ( $state['entities'] ?? array() ), array_flip( Runner::phases() ) );
		foreach ( $entities as $entity => $progress ) {
			$total = (int) ( $progress['total'] ?? 0 );
			$sent  = (int) ( $progress['sent'] ?? 0 );
			$pct   = $total > 0 ? min( 100, (int) floor( $sent * 100 / $total ) ) : 100;
			self::row(
				(string) ( $names[ $entity ] ?? $entity ),
				esc_html( number_format_i18n( $sent ) . ' / ' . number_format_i18n( $total ) ) . ' <progress max="100" value="' . esc_attr( (string) $pct ) . '" style="vertical-align:middle;width:180px"></progress>'
			);
		}
		echo '</tbody></table>';
		if ( ! empty( $state['error'] ) ) {
			echo '<p style="color:#b32d2e">' . esc_html( (string) $state['error'] ) . '</p>';
		}
		if ( ! empty( $state['warning'] ) ) {
			echo '<p style="color:#996800">' . esc_html( (string) $state['warning'] ) . '</p>';
		}
	}

	/**
	 * Botón «Importar y enviar ahora» (Admin\SyncNow): repite tramos por AJAX hasta terminar y muestra el avance.
	 */
	private static function render_sync_now(): void {
		echo '<div class="card" style="max-width:none"><p>' . esc_html__( 'La importación y el envío corren solos en segundo plano. Si no avanzan (por ejemplo, porque las tareas programadas de WordPress no corren), hazlo desde aquí y deja esta página abierta hasta que termine.', 'imagina-growth' ) . '</p>';
		echo '<p><button type="button" class="button button-primary" id="igr-sync-now">' . esc_html__( 'Importar y enviar ahora', 'imagina-growth' ) . '</button> <span id="igr-sync-msg" aria-live="polite"></span></p>';
		echo '<div id="igr-sync-progress"></div></div>';
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => SyncNow::ACTION,
			'nonce'  => wp_create_nonce( SyncNow::ACTION ),
			'names'  => array(
				'products'      => __( 'Productos', 'imagina-growth' ),
				'categories'    => __( 'Categorías', 'imagina-growth' ),
				'customers'     => __( 'Clientes', 'imagina-growth' ),
				'orders'        => __( 'Pedidos', 'imagina-growth' ),
				'refunds'       => __( 'Reembolsos', 'imagina-growth' ),
				'reviews'       => __( 'Reseñas', 'imagina-growth' ),
				'subscriptions' => __( 'Suscripciones', 'imagina-growth' ),
			),
			'text'   => array(
				'working' => __( 'Importando y enviando… no cierres esta página.', 'imagina-growth' ),
				'sent'    => __( 'enviados en esta sesión', 'imagina-growth' ),
				'pending' => __( 'pendientes', 'imagina-growth' ),
				'done'    => __( 'Listo: todo quedó importado y enviado a Imagina Growth.', 'imagina-growth' ),
				'error'   => __( 'Se detuvo por un error:', 'imagina-growth' ),
				'stuck'   => __( 'No hubo avance en varios intentos. Revisa la pestaña Diagnóstico.', 'imagina-growth' ),
				'network' => __( 'No se pudo hablar con tu propio sitio (la petición falló o tardó demasiado). Intenta de nuevo.', 'imagina-growth' ),
				'dead'    => __( 'datos que no se pudieron enviar (ver Diagnóstico)', 'imagina-growth' ),
			),
		);
		$js     = 'window.igrSyncNow=' . wp_json_encode( $config ) . ';' . <<<'JS'
(function(){
var c=window.igrSyncNow,b=document.getElementById('igr-sync-now'),m=document.getElementById('igr-sync-msg'),p=document.getElementById('igr-sync-progress');
if(!b){return;}
var total=0,idle=0,last=-1;
function fmt(n){return Number(n).toLocaleString();}
function draw(d){
  var st=document.getElementById('igr-backfill-static');if(st){st.style.display='none';}
  var h='<table class="widefat striped"><tbody>';
  (d.entities||[]).forEach(function(e){var pct=e.total>0?Math.min(100,Math.floor(e.sent*100/e.total)):100;
    h+='<tr><td>'+(c.names[e.key]||e.key)+'</td><td>'+fmt(e.sent)+' / '+fmt(e.total)+' <progress max="100" value="'+pct+'" style="vertical-align:middle;width:180px"></progress></td></tr>';});
  h+='</tbody></table><p>'+fmt(total)+' '+c.text.sent+' · '+fmt(d.pending)+' '+c.text.pending+(d.dead>0?' · '+fmt(d.dead)+' '+c.text.dead:'')+'</p>';
  p.innerHTML=h;
}
function stop(msg,color){b.disabled=false;m.textContent=msg;m.style.color=color||'';}
function step(first){
  var f=new FormData();f.append('action',c.action);f.append('nonce',c.nonce);if(first){f.append('first','1');}
  fetch(c.url,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(r){
    if(!r||!r.success){stop(c.text.error+' '+((r&&r.data&&r.data.message)||''),'#b32d2e');return;}
    var d=r.data;total+=d.sent;draw(d);
    if(d.error){stop(c.text.error+' '+d.error,'#b32d2e');return;}
    if(d.done){stop(c.text.done,'#008a20');return;}
    var mark=d.pending+'/'+total+'/'+JSON.stringify(d.entities);
    idle=(mark===last&&!d.busy)?idle+1:0;last=mark;
    if(idle>=5){stop(c.text.stuck,'#996800');return;}
    setTimeout(function(){step(false);},d.busy?3000:300);
  }).catch(function(){stop(c.text.network,'#b32d2e');});
}
b.addEventListener('click',function(){b.disabled=true;total=0;idle=0;last=-1;m.style.color='';m.textContent=c.text.working;step(true);});
})();
JS;
		wp_print_inline_script_tag( $js );
	}

	/**
	 * Pestaña Diagnóstico.
	 */
	private static function render_diagnostics(): void {
		$report = Diagnostics::report();
		$lag    = (int) $report['action_scheduler']['lag_minutes'];
		if ( $lag > 10 ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html(
				/* translators: %d: minutos de retraso. */
				sprintf( __( 'Las tareas programadas van %d minutos atrasadas.', 'imagina-growth' ), $lag )
			) . '</strong> ' . esc_html__( 'Tu sitio recibe pocas visitas y WordPress no alcanza a correr sus tareas programadas a tiempo. Pídele a tu hosting que las active cada minuto (le sirven estos comandos):', 'imagina-growth' ) . '</p><p><code>wp action-scheduler run --group=imagina-growth</code><br><code>wp cron event run --due-now</code></p></div>';
		}
		echo '<h2>' . ( Woo::active() ? esc_html__( 'Datos de tu tienda por enviar', 'imagina-growth' ) : esc_html__( 'Datos de tu sitio por enviar', 'imagina-growth' ) ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'El plugin guarda cada pedido, carrito o cliente en tu sitio y lo envía a Imagina Growth cada minuto. Si algo falla, se reintenta solo y no se pierde nada.', 'imagina-growth' ) . '</p>';
		echo '<table class="widefat striped"><tbody>';
		foreach ( array( 'pending', 'sending', 'sent', 'dead' ) as $key ) {
			self::row( Wording::status( $key ), esc_html( number_format_i18n( (int) $report['outbox'][ $key ] ) ) );
		}
		self::row( __( 'El que más lleva esperando', 'imagina-growth' ), esc_html( Wording::ago( isset( $report['outbox']['oldest_pending_at'] ) ? (string) $report['outbox']['oldest_pending_at'] : null ) ) );
		echo '</tbody></table>';
		$guard = is_array( $report['outbox_guard'] ?? null ) ? $report['outbox_guard'] : array();
		if ( ! empty( $guard['since'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				/* translators: %s: hace cuánto (p. ej. «hace 2 horas»). */
				sprintf( __( 'Hay demasiados datos de carritos por enviar (%s): los nuevos no se guardan hasta que la cola baje. Los pedidos, clientes y formularios siguen entrando completos.', 'imagina-growth' ), Wording::ago( gmdate( 'c', (int) $guard['since'] ) ) )
			) . '</p></div>';
		}
		$privacy = count( PrivacyTools::failed() );
		if ( $privacy > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				/* translators: %d: número de solicitudes. */
				sprintf( _n( '%d solicitud de privacidad no llegó a Imagina Growth después de varios intentos.', '%d solicitudes de privacidad no llegaron a Imagina Growth después de varios intentos.', $privacy, 'imagina-growth' ), $privacy )
			) . ' ' . esc_html__( 'Por seguridad, el plugin ya no guarda esos correos: repítelas desde Herramientas → Exportar o Borrar datos personales cuando el sitio esté conectado.', 'imagina-growth' ) . '</p></div>';
		}
		echo '<p>';
		self::form( 'igr_flush', '<button class="button">' . esc_html__( 'Enviar ahora', 'imagina-growth' ) . '</button>', true );
		if ( (int) $report['outbox']['dead'] > 0 ) {
			self::form( 'igr_retry_dead', '<button class="button">' . esc_html__( 'Volver a intentar los que fallaron', 'imagina-growth' ) . '</button>', true );
		}
		echo '</p>';
		$dead = Outbox::dead( 20 );
		if ( array() !== $dead ) {
			echo '<h3>' . esc_html__( 'Los últimos que no se pudieron enviar', 'imagina-growth' ) . '</h3><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Dato', 'imagina-growth' ) . '</th><th>' . esc_html__( 'Intentos', 'imagina-growth' ) . '</th><th>' . esc_html__( 'Qué pasó', 'imagina-growth' ) . '</th></tr></thead><tbody>';
			foreach ( $dead as $row ) {
				printf( '<tr><td>%s</td><td>%d</td><td>%s</td></tr>', esc_html( Wording::event( (string) $row['event'] ) ), (int) $row['attempts'], esc_html( Wording::error( (string) $row['last_error'] ) ) );
			}
			echo '</tbody></table>';
		}
		echo '<h2>' . esc_html__( 'Si soporte te lo pide', 'imagina-growth' ) . '</h2>';
		echo '<details><summary>' . esc_html__( 'Ver el informe técnico (cópialo y envíalo a soporte)', 'imagina-growth' ) . '</summary>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: código del sitio. */
				__( 'Código del sitio: %s. El informe no trae datos de tus clientes.', 'imagina-growth' ),
				Connection::site_id()
			)
		) . '</p>';
		echo '<textarea readonly rows="16" style="width:100%;font-family:monospace">' . esc_textarea( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</textarea></details>';
	}

	/**
	 * Pestaña «Datos»: qué recoge el sitio.
	 */
	private static function render_data(): void {
		$s       = Settings::all();
		$banner  = ConsentState::banner();
		$forms   = FormCollector::detected();
		$custom  = null !== $s['excluded_roles'];
		$checked = static fn( bool $on ): string => $on ? ' checked' : '';
		$inner   = '<table class="form-table" role="presentation"><tbody>';
		$inner  .= '<tr><th scope="row">' . esc_html__( 'Seguimiento en el navegador', 'imagina-growth' ) . '</th><td><label><input type="checkbox" name="igr_tracker" value="1"' . $checked( (bool) $s['tracker'] ) . '> ' . esc_html__( 'Cargar el script de seguimiento (máximo 6 KB) en las páginas del sitio', 'imagina-growth' ) . '</label></td></tr>';
		$inner  .= '<tr><th scope="row">' . esc_html__( 'Roles que no se miden', 'imagina-growth' ) . '</th><td><label><input type="checkbox" name="igr_roles_custom" value="1"' . $checked( $custom ) . '> ' . esc_html__( 'Elegir aquí en lugar de usar los del panel de Imagina Growth', 'imagina-growth' ) . '</label><br>';
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$on     = $custom && in_array( $role, (array) $s['excluded_roles'], true );
			$inner .= '<label style="display:inline-block;margin:4px 12px 0 0"><input type="checkbox" name="igr_roles[]" value="' . esc_attr( (string) $role ) . '"' . $checked( $on ) . '> ' . esc_html( translate_user_role( (string) $name ) ) . '</label>';
		}
		$inner .= '</td></tr>';
		$inner .= '<tr><th scope="row">' . esc_html__( 'Formularios', 'imagina-growth' ) . '</th><td><label><input type="checkbox" name="igr_forms" value="1"' . $checked( (bool) $s['forms'] ) . '> ' . esc_html__( 'Registrar los envíos de formularios como leads', 'imagina-growth' ) . '</label><p class="description">' . esc_html(
			array() === $forms
				? __( 'No se detectó ningún plugin de formularios compatible.', 'imagina-growth' )
				/* translators: %s: lista de plugins de formularios. */
				: sprintf( __( 'Detectados: %s.', 'imagina-growth' ), implode( ', ', $forms ) )
		) . '</p></td></tr>';
		$inner .= '<tr><th scope="row">' . esc_html__( 'Atribución de WhatsApp', 'imagina-growth' ) . '</th><td><label><input type="checkbox" name="igr_wa_ref" value="1"' . $checked( (bool) $s['wa_ref'] ) . '> ' . esc_html__( 'Agregar una referencia corta al mensaje de los enlaces de WhatsApp', 'imagina-growth' ) . '</label>';
		$inner .= '<p><label>' . esc_html__( 'Números del negocio (con indicativo, separados por coma)', 'imagina-growth' ) . '<br><input type="text" class="regular-text" name="igr_wa_numbers" value="' . esc_attr( implode( ', ', (array) $s['wa_numbers'] ) ) . '" placeholder="573001234567"></label></p>';
		$inner .= '<p><label>' . esc_html__( 'Formato del mensaje', 'imagina-growth' ) . '<br><input type="text" class="regular-text" name="igr_wa_format" value="' . esc_attr( (string) $s['wa_format'] ) . '"></label></p><p class="description">' . esc_html__( 'Debe contener {token}; {text} es el mensaje original.', 'imagina-growth' ) . '</p></td></tr>';
		$inner .= '<tr><th scope="row">' . esc_html__( 'Consentimiento de cookies', 'imagina-growth' ) . '</th><td>';
		$chosen = ConsentState::workspace_mode();
		$modes  = array(
			'strict'   => __( 'Estricto: sin aceptar no se guarda ningún identificador', 'imagina-growth' ),
			'informed' => __( 'Informado: se mide desde la primera visita y se respeta el rechazo', 'imagina-growth' ),
		);
		$inner .= '<p><strong>' . esc_html( $modes[ ConsentState::mode() ] ?? '' ) . '</strong><br><span class="description">' . esc_html(
			'auto' === $chosen || ! Banners::readable( $banner )
				? __( 'Según el sitio, como está elegido en el panel de Imagina Growth: estricto si hay aviso de cookies, informado si no.', 'imagina-growth' )
				: __( 'Elegido en el panel de Imagina Growth (Consentimiento).', 'imagina-growth' )
		) . '</span></p>';
		if ( 'strict' === $chosen && 'igr-banner' === $banner && ! $s['banner'] ) {
			$inner .= '<p class="description">' . esc_html__( 'El sitio no tiene aviso de cookies y el modo es estricto: se muestra el aviso liviano de Imagina Growth para que el visitante pueda aceptar.', 'imagina-growth' ) . '</p>';
		}
		if ( in_array( $banner, array( 'none', 'igr-banner' ), true ) ) {
			$inner .= '<label><input type="checkbox" name="igr_banner" value="1"' . $checked( (bool) $s['banner'] ) . '> ' . esc_html__( 'Mostrar un aviso de cookies liviano de Imagina Growth', 'imagina-growth' ) . '</label><p class="description">' . esc_html__( 'Sin aviso, se mide la analítica y nunca se activan las cookies de anuncios.', 'imagina-growth' ) . '</p>';
		} else {
			$inner .= '<input type="hidden" name="igr_banner" value="' . ( $s['banner'] ? '1' : '' ) . '">';
			$inner .= Banners::readable( $banner )
				/* translators: %s: plugin de cookies. */
				? '<p>' . esc_html( sprintf( __( 'Se respeta la decisión del visitante en %s.', 'imagina-growth' ), Banners::name( $banner ) ) ) . '</p>'
				/* translators: %s: plugin de cookies. */
				: '<p style="color:#b32d2e">' . esc_html( sprintf( __( 'Tu aviso de cookies (%s) no dice quién aceptó, así que no se mide a nadie. Instala el plugin gratuito WP Consent API, que lo conecta, o cambia tu aviso por el de Imagina Growth.', 'imagina-growth' ), Banners::name( $banner ) ) ) . '</p>';
		}
		$inner .= '</td></tr>';
		$inner .= '<tr><th scope="row">' . esc_html__( 'Dominio de la cookie', 'imagina-growth' ) . '</th><td><input type="text" class="regular-text" name="igr_cookie_domain" value="' . esc_attr( (string) $s['cookie_domain'] ) . '" placeholder=".tienda.co"><p class="description">' . esc_html__( 'Solo si la tienda y el sitio usan subdominios distintos. Vacío = el dominio actual.', 'imagina-growth' ) . '</p></td></tr>';
		$inner .= '</tbody></table><p><button class="button button-primary">' . esc_html__( 'Guardar', 'imagina-growth' ) . '</button></p>';
		self::form( 'igr_settings', $inner );
	}

	/**
	 * Pestaña «En el sitio»: elementos automáticos y cómo poner los slots.
	 */
	private static function render_onsite(): void {
		$s       = Settings::all();
		$trk     = TrackerConfig::get();
		$active  = is_array( $trk['ons'] ?? null ) ? $trk['ons'] : array();
		$checked = static fn( bool $on ): string => $on ? ' checked' : '';
		$rows    = array(
			'bis'             => array( __( '«Avísame cuando vuelva» en los productos agotados y en las opciones agotadas (talla, color)', 'imagina-growth' ), 'bis' ),
			'price_drop'      => array( __( '«Avísame si baja de precio» en los productos con stock', 'imagina-growth' ), 'pd' ),
			'points'          => array( __( '«Gana N puntos» en la ficha y en el carrito', 'imagina-growth' ), 'points' ),
			'rewards'         => array( __( '«Mis recompensas» en Mi cuenta', 'imagina-growth' ), 'rw' ),
			'wallet'          => array( __( '«Usar saldo» en el checkout', 'imagina-growth' ), 'wallet' ),
			'top_banner'      => array( __( 'Banner por segmento arriba de la página', 'imagina-growth' ), 'top' ),
			'reco_product'    => array( __( '«Se compran juntos» con «Llévalos juntos» en la ficha del producto', 'imagina-growth' ), 'rp' ),
			'reco_cart'       => array( __( '«Completa tu compra» en el carrito', 'imagina-growth' ), 'rc' ),
			'points_checkout' => array( __( 'Canjear puntos por un descuento en el checkout', 'imagina-growth' ), 'pc' ),
			'affiliate_codes' => array( __( 'Código de descuento único para quien llega por el enlace de un afiliado', 'imagina-growth' ), 'aff' ),
			'product_qa'      => array( __( 'Pestaña «Preguntas frecuentes» en la ficha del producto', 'imagina-growth' ), 'qa' ),
			'push'            => array( __( 'Avisos del navegador: tarjeta en el carrito y «Avísame en este navegador»', 'imagina-growth' ), 'ps' ),
		);
		$inner   = '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Elementos automáticos', 'imagina-growth' ) . '</th><td>';
		foreach ( $rows as $key => [ $label, $flag ] ) {
			$inner .= '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="igr_' . esc_attr( $key ) . '" value="1"' . $checked( (bool) $s[ $key ] ) . '> ' . esc_html( $label ) . '</label>';
			if ( (bool) $s[ $key ] && empty( $active[ $flag ] ) ) {
				$inner .= '<p class="description" style="margin:-4px 0 8px 24px">' . esc_html__( 'Se mostrará cuando el módulo esté activo en el panel de Imagina Growth.', 'imagina-growth' ) . '</p>';
			} elseif ( 'push' === $key && ! empty( $active[ $flag ] ) ) {
				$inner .= '<p class="description" style="margin:-4px 0 8px 24px">' . esc_html( self::push_status( BrowserPush::public_key() ) ) . '</p>';
			}
		}
		// 0.1.32 (hub 0.91.0): apagado de fábrica; necesita el formulario de casos encendido en el panel.
		if ( Woo::active() ) {
			$inner .= '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="igr_order_help" value="1"' . $checked( (bool) $s['order_help'] ) . '> ' . esc_html__( 'Botón «Tengo un problema con este pedido» en Mi cuenta → Pedidos: abre tu formulario con el número ya puesto', 'imagina-growth' ) . '</label>';
			if ( (bool) $s['order_help'] && empty( $active['oh'] ) ) {
				$inner .= '<p class="description" style="margin:-4px 0 8px 24px">' . esc_html__( 'Se verá cuando enciendas el formulario de peticiones, quejas y reclamos en el panel de Imagina Growth: Casos → Formulario.', 'imagina-growth' ) . '</p>';
			}
		}
		// 0.1.27: una ficha de Elementor u otro constructor no usa los ganchos de WooCommerce y estos tres no aparecían solos.
		$inner .= '<p class="description">' . esc_html__( '¿No ves «Avísame», «Gana N puntos» o «Se compran juntos» en la ficha? Pasa cuando está hecha con Elementor u otro constructor. Pon ahí su widget de Elementor o su shortcode, que están más abajo. Si tu tema ya lo muestra solo, no sale dos veces.', 'imagina-growth' ) . '</p>';
		$inner .= '</td></tr></tbody></table><p><button class="button button-primary">' . esc_html__( 'Guardar', 'imagina-growth' ) . '</button></p>';
		self::form( 'igr_onsite', $inner );
		echo '<h2>' . esc_html__( 'Dónde poner los widgets', 'imagina-growth' ) . '</h2><p>' . esc_html__( 'Los popups, barras y el botón de WhatsApp se configuran en el panel de Imagina Growth y aparecen solos. Para los elementos incrustados usa un bloque «Imagina Growth», un widget de Elementor o un shortcode:', 'imagina-growth' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		foreach (
			array(
				'[igr_form id="wg_…"]'              => __( 'Formulario incrustado', 'imagina-growth' ),
				'[igr_quiz id="wg_…"]'              => __( 'Quiz', 'imagina-growth' ),
				'[igr_reco type="bought_together"]' => __( 'Recomendaciones: para_ti, bought_together, recently_viewed, best_sellers_category, trending o complete_cart', 'imagina-growth' ),
				'[igr_reco type="bought_together" bundle="1"]' => __( '«Llévalos juntos» en la ficha: el producto y los que se compran con él, con el total y un solo botón', 'imagina-growth' ),
				'[igr_avisame]'                     => __( '«Avísame cuando vuelva» en la ficha (con price_drop="1", también «Avísame si baja de precio»)', 'imagina-growth' ),
				'[igr_puntos]'                      => __( '«Gana N puntos» en la ficha', 'imagina-growth' ),
				'[igr_reviews layout="carousel"]'   => __( 'Reseñas: list, carousel, gallery o badge', 'imagina-growth' ),
				'[igr_loyalty]'                     => __( 'Mis recompensas (solo en páginas con sesión)', 'imagina-growth' ),
				'[igr_preguntas]'                   => __( 'Preguntas frecuentes del producto (en la ficha toma el producto actual; en otra página, id="88")', 'imagina-growth' ),
				'[igr_ayuda]'                       => self::help_note( ! empty( $active['hp'] ), __( 'El buscador de tu página de ayuda con sus temas (o style="button" y style="link")', 'imagina-growth' ), __( 'Se verá cuando la publiques en el panel: Agente con IA → Conocimiento → Página de ayuda.', 'imagina-growth' ) ),
				'[igr_pqr]'                         => self::help_note( ! empty( $active['cf'] ), __( 'Botón a tu formulario de peticiones, quejas y reclamos', 'imagina-growth' ), __( 'Se verá cuando lo enciendas en el panel: Casos → Formulario.', 'imagina-growth' ) ),
			) as $code => $what
		) {
			echo '<tr><td><code>' . esc_html( $code ) . '</code></td><td>' . esc_html( $what ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Lo que hace un código y, si todavía no pinta nada, qué falta (0.1.32).
	 *
	 * @param bool   $on   ¿Encendido en el panel?
	 * @param string $what Qué pinta.
	 * @param string $lack Qué falta.
	 */
	private static function help_note( bool $on, string $what, string $lack ): string {
		return $on ? $what : $what . '. ' . $lack;
	}

	/**
	 * Estado de los avisos del navegador con la llave que mandó el hub (solo se muestran sus últimos caracteres).
	 *
	 * @param string $key Llave pública VAPID de `/v1/s/config` (vacía si no llegó).
	 */
	public static function push_status( string $key ): string {
		if ( '' === $key ) {
			return __( 'Activos, pero el panel todavía no mandó la llave del navegador: los avisos empiezan cuando llegue.', 'imagina-growth' );
		}
		/* translators: %s: últimos caracteres de la llave pública de los avisos del navegador. */
		return sprintf( __( 'Activos (llave del navegador …%s). Los textos y dónde preguntar se cambian en el panel de Imagina Growth, en «En tu web».', 'imagina-growth' ), substr( $key, -6 ) );
	}

	/**
	 * Pestaña Avanzado.
	 */
	private static function render_advanced(): void {
		if ( ! Connection::is_connected() ) {
			echo '<p>' . esc_html__( 'Conecta el sitio para ver estas opciones.', 'imagina-growth' ) . '</p>';
			return;
		}
		$state = Runner::state();
		echo '<h2>' . esc_html__( 'Importación histórica', 'imagina-growth' ) . '</h2>';
		self::form(
			'igr_backfill',
			'<label>' . esc_html__( 'Desde', 'imagina-growth' ) . ' <input type="date" name="igr_from" value="' . esc_attr( (string) ( $state['from'] ?? '' ) ) . '"></label> <input type="hidden" name="igr_mode" value="start"><button class="button">' . esc_html__( 'Importar de nuevo', 'imagina-growth' ) . '</button>'
		);
		if ( in_array( $state['status'] ?? '', array( 'queued', 'running', 'paused' ), true ) ) {
			$mode = 'paused' === $state['status'] ? 'resume' : 'pause';
			self::form( 'igr_backfill', '<input type="hidden" name="igr_mode" value="' . esc_attr( $mode ) . '"><button class="button">' . esc_html( 'pause' === $mode ? __( 'Pausar', 'imagina-growth' ) : __( 'Reanudar', 'imagina-growth' ) ) . '</button>' );
		}
		echo '<h2>' . esc_html__( 'Desconectar', 'imagina-growth' ) . '</h2><p>' . esc_html__( 'Se borran las claves del sitio y se detiene el envío de datos.', 'imagina-growth' ) . '</p>';
		self::form(
			'igr_disconnect',
			'<label><input type="checkbox" name="igr_wipe" value="1"> ' . esc_html__( 'Borrar también la copia local de los datos enviados', 'imagina-growth' ) . '</label><br><br><button class="button button-link-delete" onclick="return confirm(\'' . esc_js( __( '¿Desconectar el sitio de Imagina Growth?', 'imagina-growth' ) ) . '\')">' . esc_html__( 'Desconectar', 'imagina-growth' ) . '</button>'
		);
	}

	/**
	 * Avisos.
	 *
	 * @param string $notice Clave del aviso.
	 * @param string $error  Mensaje de error.
	 */
	private static function notices( string $notice, string $error ): void {
		$messages = array(
			'connected'    => __( '¡Listo! El sitio quedó conectado y empezó la importación del historial.', 'imagina-growth' ),
			'disconnected' => __( 'El sitio se desconectó.', 'imagina-growth' ),
			'backfill'     => __( 'La importación histórica quedó en cola.', 'imagina-growth' ),
			'retry'        => __( 'Los datos que fallaron se volverán a intentar en el próximo envío.', 'imagina-growth' ),
			'flush'        => __( 'El envío quedó en cola.', 'imagina-growth' ),
			'saved'        => __( 'Los ajustes se guardaron.', 'imagina-growth' ),
			'address'      => __( 'Se está revisando la respuesta. Recarga esta página en un minuto.', 'imagina-growth' ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
		}
		if ( '' !== $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
	}

	/**
	 * Fila de tabla.
	 *
	 * @param string $label Etiqueta.
	 * @param string $html  Valor (ya escapado).
	 */
	private static function row( string $label, string $html ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html llega escapado desde esta clase.
		echo '<tr><th style="width:240px">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>';
	}

	/**
	 * Formulario hacia admin-post.php con nonce.
	 *
	 * @param string $action Acción.
	 * @param string $inner  Contenido (ya escapado).
	 * @param bool   $inline En línea.
	 */
	private static function form( string $action, string $inner, bool $inline = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $inline ? ' style="display:inline-block;margin-right:8px"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Construido con funciones de escape en esta clase.
		echo $inner;
		echo '</form>';
	}

	/**
	 * Verifica permiso y nonce.
	 *
	 * @param string $action Acción.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permiso para hacer esto.', 'imagina-growth' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Guarda el mensaje de un error para el usuario actual (5 minutos) y devuelve el argumento de la URL, sin el texto:
	 * un enlace con `?igr_error=…` no puede poner un aviso falso en el panel (G17).
	 *
	 * @param \WP_Error $error Error.
	 * @return array<string, string>
	 */
	private static function error_args( \WP_Error $error ): array {
		set_transient( self::error_key(), mb_substr( $error->get_error_message(), 0, 500 ), 5 * MINUTE_IN_SECONDS );
		return array( 'igr_error' => '1' );
	}

	/**
	 * El error guardado para el usuario actual (se muestra una vez).
	 */
	private static function take_error(): string {
		$message = get_transient( self::error_key() );
		if ( ! is_string( $message ) || '' === $message ) {
			return '';
		}
		delete_transient( self::error_key() );
		return sanitize_text_field( $message );
	}

	/**
	 * Clave del error guardado del usuario actual.
	 */
	private static function error_key(): string {
		return 'igr_admin_error_' . get_current_user_id();
	}

	/**
	 * Vuelve a la página con parámetros.
	 *
	 * @param array<string, string> $args Parámetros.
	 */
	private static function redirect( array $args ): void {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}
}
