<?php
/**
 * Un sitio de WordPress de verdad para probar la actualización del plugin (`UpgradeFromOldVersionTest`): cada paso es una petición
 * aparte (un proceso), como en el admin. La clave es el segundo: la versión de antes ya está en memoria cuando el instalador de
 * WordPress reemplaza su carpeta por la nueva.
 *
 *   php site.php install    carpeta             instala WordPress y activa y conecta el plugin que hay en la carpeta
 *   php site.php replace    carpeta zip         «Subir plugin» → «Reemplazar el actual con el subido»
 *   php site.php update     carpeta zip         «Actualizar» desde la lista de plugins (y las actualizaciones automáticas)
 *   php site.php later      carpeta             una visita al admin unos minutos después
 *
 * Escribe un JSON en la última línea. Si la petición muere, no hay JSON y sale con otro código.
 *
 * @package ImaginaGrowth\Connector
 */

// phpcs:disable -- Script de pruebas fuera de WordPress.

declare(strict_types=1);

[, $igr_step, $igr_dir] = $argv;
$igr_zip                = $argv[3] ?? '';
$igr_wc                 = (string) getenv( 'IGR_UPGRADE_WC_DIR' );

define( 'WP_CONTENT_DIR', $igr_dir );
define( 'WP_PLUGIN_DIR', $igr_dir . '/plugins' );
define( 'FS_METHOD', 'direct' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
require dirname( __DIR__, 2 ) . '/wp-tests-config.php';
$table_prefix = 'wpup_';

$_SERVER['HTTP_HOST']       = 'tienda.test';
$_SERVER['SERVER_NAME']     = 'tienda.test';
$_SERVER['REQUEST_URI']     = '/wp-admin/update.php';
$_SERVER['PHP_SELF']        = '/wp-admin/update.php';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';

const IGR_PLUGIN_UNDER_TEST = 'imagina-growth-connector/imagina-growth-connector.php';

/** Otro plugin del sitio, que cambia de versión en la misma petición. */
function igr_other_plugin( string $version ): void {
	if ( ! is_dir( WP_PLUGIN_DIR . '/otro' ) ) {
		mkdir( WP_PLUGIN_DIR . '/otro' );
	}
	file_put_contents( WP_PLUGIN_DIR . '/otro/otro.php', "<?php\n/**\n * Plugin Name: Otro\n * Version: {$version}\n */\n" );
}

if ( 'install' === $igr_step ) {
	define( 'WP_INSTALLING', true );
	mysqli_report( MYSQLI_REPORT_OFF );
	[ $igr_host, $igr_port ] = array_pad( explode( ':', DB_HOST ), 2, '3306' );
	$igr_db                  = new mysqli( $igr_host, DB_USER, DB_PASSWORD, DB_NAME, (int) $igr_port );
	$igr_tables              = $igr_db->query( "SHOW TABLES LIKE 'wpup\\_%'" );
	foreach ( $igr_tables->fetch_all() as $igr_row ) {
		$igr_db->query( "DROP TABLE `{$igr_row[0]}`" );
	}
	$igr_db->close();
}
define( 'WP_ADMIN', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DISABLE_FATAL_ERROR_HANDLER', true );
ini_set( 'log_errors', '0' ); // Los avisos de WordPress no interesan: el error fatal se escribe aparte.
ob_start();
require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
$GLOBALS['menu']    = array();
$GLOBALS['submenu'] = array();
$GLOBALS['pagenow'] = 'update.php';

$igr_out = array();

// También los errores de `shutdown`, donde PHP ya no llama a las funciones que faltan.
set_exception_handler(
	static function ( Throwable $e ): void {
		fwrite( STDERR, $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine() );
		exit( 255 );
	}
);

// Lo que la petición hace al terminar también cuenta: los avisos en lote salen en `shutdown`.
register_shutdown_function(
	static function () use ( &$igr_out ): void {
		$error = error_get_last();
		if ( null !== $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			fwrite( STDERR, $error['message'] );
			return;
		}
		global $wpdb;
		$wpdb->suppress_errors();
		$igr_out['version']   = IGR_VERSION;
		$igr_out['on_disk']   = get_file_data( WP_PLUGIN_DIR . '/' . IGR_PLUGIN_UNDER_TEST, array( 'v' => 'Version' ) )['v'];
		$igr_out['active']    = in_array( IGR_PLUGIN_UNDER_TEST, (array) get_option( 'active_plugins' ), true );
		$igr_out['events']    = array_map( static fn ( string $json ): array => (array) json_decode( $json, true ), $wpdb->get_col( "SELECT payload FROM {$wpdb->prefix}igr_outbox ORDER BY id" ) );
		$igr_out['db_error']  = $wpdb->last_error;
		$igr_out['connected'] = \ImaginaGrowth\Connector\Connection\Connection::is_connected();
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		echo "\n" . json_encode( $igr_out );
	}
);

if ( 'install' === $igr_step ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	add_filter( 'pre_wp_mail', '__return_true' );
	wp_install( 'Tienda de prueba', 'admin', 'admin@example.org', false, '', 'no-importa' );
	wp_set_current_user( 1 );
	igr_other_plugin( '1.0' );
	activate_plugin( 'otro/otro.php' );
	if ( '' !== $igr_wc ) {
		activate_plugin( 'woocommerce/woocommerce.php' );
	}
	$igr_result = activate_plugin( IGR_PLUGIN_UNDER_TEST );
	if ( is_wp_error( $igr_result ) ) {
		fwrite( STDERR, $igr_result->get_error_message() );
		exit( 1 );
	}
	\ImaginaGrowth\Connector\Connection\Connection::store(
		array(
			'signature'  => null,
			'site_id'    => 'st_01JD3QF0A1B2C3D4E5F6G7H8J9',
			'public_key' => 'pk_' . str_repeat( 'a', 32 ),
			'secret'     => str_repeat( 'ab', 32 ),
			'workspace'  => array( 'id' => 'ws_01JD3QF0A1B2C3D4E5F6G7H8J9', 'name' => 'Pinturas La 14' ),
			'endpoints'  => array( 'ingest_server' => 'http://hub.test/v1/s', 'ingest_browser' => 'http://hub.test/v1/b', 'api' => 'http://hub.test/' ),
		)
	);
} else {
	wp_set_current_user( 1 );
	if ( 'later' === $igr_step ) {
		// El plugin compara las versiones cada cinco minutos como mucho.
		update_option( 'igr_versions', array( 'checked_at' => 0 ) + (array) get_option( 'igr_versions' ), false );
	}
	foreach ( array( '_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes' ) as $igr_check ) {
		remove_action( 'admin_init', $igr_check );
	}
	do_action( 'admin_menu', '' );
	do_action( 'admin_init' );
	set_current_screen( 'update' );
	do_action( 'admin_enqueue_scripts', 'update.php' );
	do_action( 'admin_notices' );
	if ( 'replace' === $igr_step || 'update' === $igr_step ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$igr_upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		igr_other_plugin( '1.1' );
		if ( '' !== $igr_wc ) {
			// Un producto guardado en la misma petición: el catálogo se anota al terminar, con los archivos ya cambiados.
			$igr_product = new WC_Product_Simple();
			$igr_product->set_name( 'Vinilo blanco' );
			$igr_product->set_regular_price( '45000' );
			$igr_product->save();
		}
		if ( 'replace' === $igr_step ) {
			$igr_out['updated'] = $igr_upgrader->install( $igr_zip, array( 'overwrite_package' => true ) );
		} else {
			set_site_transient(
				'update_plugins',
				(object) array(
					'last_checked' => time(),
					'checked'      => array( IGR_PLUGIN_UNDER_TEST => IGR_VERSION ),
					'response'     => array( IGR_PLUGIN_UNDER_TEST => (object) array( 'slug' => 'imagina-growth-connector', 'plugin' => IGR_PLUGIN_UNDER_TEST, 'new_version' => '99.0.0', 'package' => $igr_zip ) ),
				)
			);
			$igr_out['updated'] = true === is_array( $igr_upgrader->bulk_upgrade( array( IGR_PLUGIN_UNDER_TEST ) )[ IGR_PLUGIN_UNDER_TEST ] ?? null );
		}
	}
	do_action( 'admin_footer', '' );
	do_action( 'admin_print_footer_scripts' );
}
