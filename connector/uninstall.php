<?php
/**
 * Desinstalación: borra la tabla, las opciones, los transients, las tareas, los roles y las metas del plugin
 * (Installer::uninstall(), auditoría G9).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// El mismo PSR-4 mínimo del archivo principal: el plugin ya está desactivado y no cargó sus clases.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'ImaginaGrowth\\Connector\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

\ImaginaGrowth\Connector\Installer::uninstall();
