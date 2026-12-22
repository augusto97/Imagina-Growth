<?php
/**
 * Actualizar el plugin desde las versiones publicadas.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * En la petición que reemplaza el plugin conviven las clases viejas, ya en memoria, con las nuevas del disco. De la 0.1.2 a la 0.1.25
 * terminaba en `Call to undefined method RemoteConfig::schema_version()`. Aquí se repite con el zip que se publica y con el instalador
 * de WordPress, desde cada versión.
 */
final class UpgradeTest extends TestCase {

	private const OURS = 'imagina-growth-connector';

	/**
	 * Zip de la versión de este código.
	 *
	 * @var string
	 */
	private static string $zip = '';

	/**
	 * Carpeta temporal.
	 *
	 * @var string
	 */
	private static string $tmp = '';

	/**
	 * Arma el zip como en una publicación.
	 */
	public static function setUpBeforeClass(): void {
		self::$tmp      = sys_get_temp_dir() . '/igr-upgrade-' . getmypid();
		[ $code, $out ] = self::run_command( array( 'bash', dirname( __DIR__, 2 ) . '/bin/build-zip.sh', self::$tmp . '/zip' ) );
		self::assertSame( 0, $code, $out );
		self::$zip = self::$tmp . '/zip/' . self::OURS . '.zip';
	}

	/**
	 * Borra lo temporal.
	 */
	public static function tearDownAfterClass(): void {
		self::run_command( array( 'rm', '-rf', self::$tmp ) );
	}

	/**
	 * Versiones y formas de actualizar.
	 *
	 * @return iterable<string, array{string, string, string, bool}>
	 */
	public static function updates(): iterable {
		$lines = array_filter(
			(array) file( dirname( __DIR__ ) . '/fixtures/upgrade/versions.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ),
			static fn ( string $line ): bool => '#' !== $line[0]
		);
		foreach ( $lines as $line ) {
			[ $version, $tag ] = explode( ' ', $line );
			yield "{$version}, subiendo el zip" => array( $version, $tag, 'replace', true );
			if ( in_array( $version, array( '0.1.2', '0.1.25' ), true ) ) {
				yield "{$version}, desde la lista de plugins" => array( $version, $tag, 'update', true );
				yield "{$version}, sin WooCommerce"           => array( $version, $tag, 'replace', false );
			}
		}
	}

	/**
	 * La petición que actualiza termina bien, sin eventos nuevos, y la versión nueva anota lo que cambió.
	 *
	 * @dataProvider updates
	 * @param string $version Versión instalada.
	 * @param string $tag     Etiqueta que la trae.
	 * @param string $how     `replace` (subir el zip) o `update` (lista de plugins).
	 * @param bool   $woo     Con WooCommerce.
	 */
	public function test_updating_from_a_published_version( string $version, string $tag, string $how, bool $woo ): void {
		$site = self::$tmp . '/site';
		self::run_command( array( 'rm', '-rf', $site ) );
		foreach ( array( 'plugins', 'upgrade', 'uploads', 'themes' ) as $folder ) {
			mkdir( "{$site}/{$folder}", 0777, true );
		}
		$woo_dir = '';
		if ( $woo ) {
			$woo_dir = (string) ( getenv( 'WC_PLUGIN_DIR' ) ?: rtrim( (string) ( getenv( 'WP_CORE_DIR' ) ?: '/tmp/wordpress' ), '/' ) . '/wp-content/plugins/woocommerce' );
			symlink( $woo_dir, "{$site}/plugins/woocommerce" );
		}
		self::install_published( $tag, "{$site}/plugins" );

		$before = self::request( 'install', $site, $woo_dir );
		self::assertSame( $version, $before['version'], 'Versión instalada' );
		self::assertTrue( $before['connected'] );

		$update = self::request( $how, $site, $woo_dir );
		self::assertTrue( $update['updated'], 'El instalador de WordPress reemplazó el plugin' );
		self::assertSame( $version, $update['version'], 'La petición sigue con el código de antes' );
		self::assertSame( \ImaginaGrowth\Connector\Updating::VERSION, $update['on_disk'] );
		self::assertSame( array(), self::changes( $update ), 'La petición que actualiza no anota cambios' );

		$later = self::request( 'later', $site, $woo_dir );
		self::assertSame( \ImaginaGrowth\Connector\Updating::VERSION, $later['version'] );
		self::assertTrue( $later['connected'], 'La conexión sigue' );
		$expected = array(
			array( 'plugin_updated', self::OURS, $version, \ImaginaGrowth\Connector\Updating::VERSION ),
			array( 'plugin_updated', 'otro', '1.0', '1.1' ),
		);
		self::assertEqualsCanonicalizing( $expected, self::changes( $later ), 'La versión nueva anota lo que cambió, también lo de otros plugins' );
	}

	/**
	 * Cambios de versión anotados.
	 *
	 * @param array<string, mixed> $state Resultado de una petición.
	 * @return list<list<string|null>>
	 */
	private static function changes( array $state ): array {
		$out = array();
		foreach ( $state['events'] as $event ) {
			if ( 'site.changed' === $event['event'] && 'plugin_updated' === $event['properties']['change'] ) {
				$out[] = array( 'plugin_updated', $event['properties']['name'], $event['properties']['from_version'] ?? null, $event['properties']['to_version'] ?? null );
			}
		}
		return $out;
	}

	/**
	 * Copia el plugin como salió publicado (sin `vendor`, que no está en el repositorio: usa su propio cargador de clases).
	 *
	 * @param string $tag     Etiqueta.
	 * @param string $plugins Carpeta de plugins.
	 */
	private static function install_published( string $tag, string $plugins ): void {
		$repo           = dirname( __DIR__, 3 );
		[ $code, $out ] = self::run_command( array( 'bash', '-o', 'pipefail', '-c', 'git -C "$0" archive "$1" connector | tar -x -C "$2"', $repo, $tag, $plugins ) );
		self::assertSame( 0, $code, "Falta la etiqueta {$tag} (git fetch --tags): {$out}" );
		rename( "{$plugins}/connector", "{$plugins}/" . self::OURS );
	}

	/**
	 * Una petición al sitio, en su propio proceso.
	 *
	 * @param string $step    Paso de `site.php`.
	 * @param string $site    Carpeta del sitio.
	 * @param string $woo_dir WooCommerce, o vacío.
	 * @return array<string, mixed>
	 */
	private static function request( string $step, string $site, string $woo_dir ): array {
		[ $code, $out ] = self::run_command(
			array( PHP_BINARY, dirname( __DIR__ ) . '/fixtures/upgrade/site.php', $step, $site, self::$zip ),
			array( 'IGR_UPGRADE_WC_DIR' => $woo_dir ) + getenv()
		);
		self::assertSame( 0, $code, "La petición «{$step}» terminó en error: {$out}" );
		$lines = explode( "\n", trim( $out ) );
		$state = json_decode( (string) end( $lines ), true );
		self::assertIsArray( $state, $out );
		return $state;
	}

	/**
	 * Corre un programa.
	 *
	 * @param list<string>               $command Programa y argumentos.
	 * @param array<string, string>|null $env     Variables de entorno.
	 * @return array{int, string} Código de salida, y lo que escribió.
	 */
	private static function run_command( array $command, ?array $env = null ): array {
		$log     = tempnam( sys_get_temp_dir(), 'igr' );
		$process = proc_open(
			$command,
			array(
				1 => array( 'file', $log, 'a' ),
				2 => array( 'file', $log, 'a' ),
			),
			$pipes,
			null,
			$env
		);
		self::assertIsResource( $process );
		$code = proc_close( $process );
		$out  = (string) file_get_contents( $log );
		unlink( $log );
		return array( $code, $out );
	}
}
