<?php
/**
 * Activación, desactivación y migraciones de la tabla local.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector;

use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Outbox\Outbox;

/**
 * La versión del esquema vive en `igr_state` (autocargada) para no consultar en cada petición.
 */
final class Installer {

	/**
	 * Activación.
	 */
	public static function activate(): void {
		self::install();
		if ( false === get_option( Connection::STATE_OPTION ) ) {
			add_option( Connection::STATE_OPTION, array( 'db' => IGR_DB_VERSION ), '', true );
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
		Scheduler::async( Scheduler::CONFIG );
		// Una importación que falló con la versión anterior (como la de un sitio sin WooCommerce con la 0.1.4) se
		// reanuda sola: la versión nueva puede haber arreglado el motivo.
		Runner::retry_failed();
	}

	/**
	 * dbDelta de la tabla del outbox.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Outbox::schema() );
		// Esquema 2 (0.1.23): carriles y grupo para que los pedidos salgan antes (G1). Solo se marca si quedaron.
		$table = Outbox::table();
		$ready = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'grp' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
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
	 * Desinstalación: borra tabla y opciones.
	 */
	public static function uninstall(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array( 'igr_state', 'igr_connection', 'igr_remote_config', 'igr_backfill_state', 'igr_flush_status', 'igr_log', 'igr_versions', 'igr_catalog_sync', 'igr_catalog_hub_hashes', 'igr_debug_until' ) as $option ) {
			delete_option( $option );
		}
	}
}
