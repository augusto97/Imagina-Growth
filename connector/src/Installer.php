<?php
/**
 * Activación, desactivación y migraciones de la tabla local.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector;

use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Collectors\OrderChanges;
use ImaginaGrowth\Connector\Collectors\ReviewCollector;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Outbox\Outbox;

/**
 * La versión del esquema vive en `igr_state` (autocargada) para no consultar en cada petición.
 */
final class Installer {

	/**
	 * Activación. Desactivar y volver a activar es lo primero que recomienda cualquier soporte, y al desactivar se cancelan las
	 * tareas: se programan de nuevo aquí mismo (0.1.30), sin esperar a que alguien entre al administrador, y una importación a
	 * medias sigue donde iba.
	 */
	public static function activate(): void {
		self::install();
		if ( false === get_option( Connection::STATE_OPTION ) ) {
			add_option( Connection::STATE_OPTION, array( 'db' => IGR_DB_VERSION ), '', true );
		}
		if ( Connection::is_connected() ) {
			Scheduler::ensure_recurring();
			Runner::continue_pending();
		}
	}

	/**
	 * Desactivación: cancela las tareas (las claves se conservan).
	 */
	public static function deactivate(): void {
		Scheduler::unschedule_all();
	}

	/**
	 * Crea o actualiza la tabla si cambió la versión del esquema y, con una versión nueva del plugin, pide la
	 * configuración del hub enseguida (sin esperar al día siguiente): así el hub conoce la versión y los dos pasan a la
	 * firma v2 en cuanto se actualiza (docs/api-connector.md §2.3). Sin consultas: todo está en `igr_state`.
	 */
	public static function maybe_upgrade(): void {
		$state = Connection::state();
		// Si la tabla no se pudo actualizar (permisos de la base), se reintenta como mucho una vez por hora: mientras
		// tanto el outbox sigue con el esquema anterior (Outbox::has_lanes()).
		if ( ( $state['db'] ?? null ) !== IGR_DB_VERSION && time() - (int) ( $state['dbt'] ?? 0 ) > HOUR_IN_SECONDS ) {
			self::install();
		}
		if ( ( $state['pv'] ?? null ) !== IGR_VERSION ) {
			Connection::update_state( array( 'pv' => IGR_VERSION ) );
			if ( Connection::is_connected() ) {
				add_action( 'init', array( self::class, 'after_update' ), 20 );
			}
		}
	}

	/**
	 * Tras actualizar el plugin: renueva la configuración en una tarea (nunca en la petición del visitante).
	 */
	public static function after_update(): void {
		// `next` y no `async`: con la lectura diaria ya programada, `async` no encolaría otra y la versión nueva seguiría un
		// día con la configuración de antes.
		Scheduler::next( Scheduler::CONFIG, 0 );
		// Las tareas nuevas de esta versión, sin esperar a que alguien entre al admin.
		Scheduler::ensure_recurring();
		// Una importación que falló con la versión anterior (como la de un sitio sin WooCommerce con la 0.1.4) se
		// reanuda sola: la versión nueva puede haber arreglado el motivo.
		Runner::retry_failed();
		// Las reseñas que llegaron sin su texto se vuelven a mandar, una sola vez (0.1.27).
		add_option( ReviewCollector::TEXT_OPTION, 0, '', false );
	}

	/**
	 * dbDelta de la tabla del outbox.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Outbox::schema() );
		dbDelta( OrderChanges::schema() ); // Esquema 3 (0.1.27): lo último que el hub recibió de cada pedido.
		// Esquema 2 (0.1.23): carriles y grupo para que los pedidos salgan antes (G1). Solo se marca si quedaron.
		$table = Outbox::table();
		$ready = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'grp' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			&& null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( OrderChanges::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $ready ) {
			Connection::update_state( array( 'dbt' => time() ) );
			return;
		}
		// Los del navegador que ya esperaban cuentan para el tope; el resto sigue en orden de llegada (sin grupo, un
		// pedido viejo no se adelanta a su carrito).
		if ( (int) ( Connection::state()['db'] ?? 0 ) < 2 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . $table . ' SET lane = %d WHERE status IN (%s, %s) AND (event LIKE %s OR event LIKE %s OR event = %s)', Outbox::LANE_BROWSER, Outbox::STATUS_PENDING, Outbox::STATUS_SENDING, 'cart.%', 'checkout.%', 'coupon.applied' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		Connection::update_state(
			array(
				'db'  => IGR_DB_VERSION,
				'dbt' => null,
			)
		);
		Outbox::refresh_guard(); // Deja la opción autocargada: el registro de eventos la lee sin consultas.
	}

	/**
	 * Desinstalación (G9): en cada sitio de la red, la tabla del outbox, todas las opciones y transients `igr_…` (la
	 * conexión, las respuestas de comandos de 24 h, las solicitudes de privacidad con correos, los bloqueos), las
	 * tareas programadas, los roles que creó el plugin, las metas de usuario (nivel VIP y la copia del perfil) y las
	 * metas técnicas de pedidos y productos. Se quedan, porque son del negocio: los pedidos, sus notas y su registro de
	 * consentimiento (`_igr_consents`), las reseñas con sus fotos, los cupones y las preguntas frecuentes de las fichas.
	 */
	public static function uninstall(): void {
		if ( is_multisite() && function_exists( 'get_sites' ) ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				self::uninstall_site();
				restore_current_blog();
			}
			return;
		}
		self::uninstall_site();
	}

	/**
	 * Limpia el sitio actual.
	 */
	private static function uninstall_site(): void {
		global $wpdb;
		Scheduler::unschedule_all();
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DROP TABLE IF EXISTS ' . OrderChanges::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		// Los roles de los niveles VIP que creó el plugin (`customer.set_tier`, G15), sin tocar los de otros plugins.
		$roles = get_option( 'igr_roles', array() );
		foreach ( is_array( $roles ) ? $roles : array() as $role ) {
			if ( is_string( $role ) && str_starts_with( $role, 'igr_' ) ) {
				remove_role( $role );
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$like = static fn( string $prefix ): string => $wpdb->esc_like( $prefix ) . '%';
		foreach ( array( 'igr_', '_transient_igr_', '_transient_timeout_igr_', '_site_transient_igr_', '_site_transient_timeout_igr_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like( $prefix ) ) );
		}
		foreach ( array( 'igr_', '_igr_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like( $prefix ) ) );
		}
		$technical = array( '_igr_ctx', '_igr_cart_token', '_igr_paid_sent', '_igr_shipments_sent', '_igr_hash', '_igr_price', '_igr_stock_status' );
		$in        = implode( ',', array_fill( 0, count( $technical ), '%s' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ($in)", $technical ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $orders_meta === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$orders_meta} WHERE meta_key IN ($in)", $technical ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
