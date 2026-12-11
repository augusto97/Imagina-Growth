<?php
/**
 * Mi cuenta → «Mis recompensas» (connector/CLAUDE.md §10, M13 y M14).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Tracking\PageToken;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Endpoint `recompensas` de WooCommerce con el banner de la cuenta y el slot `loyalty`.
 * El contenido lo pide el tracker con `igrUser.token` (Mi cuenta no se cachea).
 *
 * Desde la 0.30.0 (W6) el programa también se ve fuera de Mi cuenta (el botón flotante de recompensas,
 * `[igr_loyalty]` y `[igr_program]` en páginas en caché): `igrConfig.account` (igual para todos) dice dónde está la
 * cuenta y `admin-ajax.php?action=igr_token` da el token de la persona con sesión solo cuando el tracker lo pide.
 */
final class Account {

	public const ENDPOINT = 'recompensas';
	public const AJAX     = 'igr_token';
	private const REWRITE = 1;

	/**
	 * Registra los hooks.
	 */
	public static function register(): void {
		if ( ! TrackerConfig::on( 'rw' ) ) {
			return;
		}
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ), 20 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( self::class, 'content' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( self::class, 'title' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( self::class, 'token' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX, array( self::class, 'token' ) );
	}

	/**
	 * `window.igrConfig.account`: Mi cuenta, «Mis recompensas», si la tienda deja crear cuentas en Mi cuenta y la URL de
	 * admin-ajax. No depende del visitante (va en páginas en caché). Null con las recompensas apagadas o sin WooCommerce.
	 *
	 * @return array{url: string, rewards: string, register: bool, ajax: string}|null
	 */
	public static function page_config(): ?array {
		if ( ! TrackerConfig::on( 'rw' ) || ! function_exists( 'wc_get_page_permalink' ) || ! function_exists( 'wc_get_account_endpoint_url' ) ) {
			return null;
		}
		return array(
			'url'      => (string) wc_get_page_permalink( 'myaccount' ),
			'rewards'  => (string) wc_get_account_endpoint_url( self::ENDPOINT ),
			'register' => 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ),
			'ajax'     => admin_url( 'admin-ajax.php' ),
		);
	}

	/**
	 * El token de `igrUser` de la persona con sesión (el mismo de Mi cuenta), o null sin sesión.
	 */
	public static function current_token(): ?string {
		$secret = Connection::secret();
		if ( ! is_user_logged_in() || '' === $secret ) {
			return null;
		}
		return PageToken::user( 'wc:' . get_current_user_id(), Connection::site_id(), $secret );
	}

	/**
	 * `admin-ajax.php?action=igr_token` → `{"token": "…"|null}`, sin caché. Solo lectura y del mismo origen: el
	 * navegador manda la cookie de sesión y otro sitio no puede leer la respuesta (sin CORS). No llama al hub.
	 */
	public static function token(): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Content-Type-Options: nosniff' );
		}
		wp_send_json( array( 'token' => self::current_token() ) );
	}

	/**
	 * WooCommerce registra el endpoint de reescritura para sus variables de consulta.
	 *
	 * @param mixed $vars Variables.
	 * @return array<string, string>
	 */
	public static function query_vars( mixed $vars ): array {
		$vars                   = is_array( $vars ) ? $vars : array();
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * «Mis recompensas» antes de «Salir».
	 *
	 * @param mixed $items Elementos del menú.
	 * @return array<string, string>
	 */
	public static function menu( mixed $items ): array {
		$items  = is_array( $items ) ? $items : array();
		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );
		$items[ self::ENDPOINT ] = __( 'Mis recompensas', 'imagina-growth' );
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	/**
	 * Título del endpoint.
	 */
	public static function title(): string {
		return __( 'Mis recompensas', 'imagina-growth' );
	}

	/**
	 * Contenido: banner de la cuenta y recompensas.
	 */
	public static function content(): void {
		echo Slots::banner( array( 'placement' => 'account' ) ) . Slots::loyalty(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
	}

	/**
	 * Refresca las reglas de reescritura solo cuando el endpoint aparece o desaparece
	 * (conectar, desconectar o cambiar el ajuste). Sin consultas: el estado está en `igr_state`.
	 */
	public static function sync_rewrite(): void {
		$want = Connection::is_connected() && TrackerConfig::on( 'rw' ) ? self::REWRITE : 0;
		$have = (int) ( Connection::state()['rw_flushed'] ?? 0 );
		if ( $want === $have ) {
			return;
		}
		flush_rewrite_rules( false );
		Connection::update_state( array( 'rw_flushed' => $want > 0 ? $want : null ) );
	}
}
