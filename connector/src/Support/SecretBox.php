<?php
/**
 * El secreto nuevo de `secret.rotate`, cifrado con el secreto que firma el comando (docs/api-connector.md §6, 0.1.23).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * `secret_box` = base64url sin relleno de `nonce (24 bytes) || sodium_crypto_secretbox(secreto, nonce, clave)`, con
 * `clave = HKDF-SHA256(secreto que firma, 32 bytes, info "igr-secret-rotate-v1")`. Así el secreto nuevo no queda en
 * claro en los registros de peticiones de WordPress (plugins de auditoría, WAF, depuración). Los mismos vectores que el
 * hub: `hub/tests/fixtures/signature/secret-box.json`.
 */
final class SecretBox {

	public const INFO = 'igr-secret-rotate-v1';

	/**
	 * Cifra (lo usa el hub; aquí, para las pruebas).
	 *
	 * @param string      $plain  Secreto nuevo.
	 * @param string      $secret Secreto que firma el comando.
	 * @param string|null $nonce  Nonce de 24 bytes (null: aleatorio).
	 */
	public static function seal( string $plain, string $secret, ?string $nonce = null ): string {
		$nonce = $nonce ?? random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::b64url( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key( $secret ) ) );
	}

	/**
	 * Abre la caja; null si no es válida o no se cifró con ese secreto.
	 *
	 * @param string $box    `secret_box`.
	 * @param string $secret Secreto que firmó el comando.
	 */
	public static function open( string $box, string $secret ): ?string {
		if ( '' === $secret || 1 !== preg_match( '/^[A-Za-z0-9_-]{40,400}$/', $box ) ) {
			return null;
		}
		$raw = base64_decode( strtr( $box, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key( $secret ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}

	/**
	 * Clave de la caja.
	 *
	 * @param string $secret Secreto que firma.
	 */
	private static function key( string $secret ): string {
		return hash_hkdf( 'sha256', $secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::INFO );
	}

	/**
	 * Base64url sin relleno.
	 *
	 * @param string $bytes Bytes.
	 */
	private static function b64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
