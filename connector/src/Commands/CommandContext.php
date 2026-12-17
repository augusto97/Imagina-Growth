<?php
/**
 * Datos del comando que se está atendiendo (solo en memoria, durante la petición).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands;

/**
 * El `request_id` (para registrar los comandos que tocan dinero) y el secreto con el que el hub firmó (para que
 * `secret.rotate` sepa si llegó firmado con el actual o con el anterior y abra el secreto nuevo cifrado, G3).
 */
final class CommandContext {

	/**
	 * Comando actual.
	 *
	 * @var array{request_id:string, command:string, secret:string}|null
	 */
	private static ?array $current = null;

	/**
	 * Fija el comando actual.
	 *
	 * @param string $request_id ID de la petición.
	 * @param string $command    Comando.
	 * @param string $secret     Secreto que firmó.
	 */
	public static function set( string $request_id, string $command, string $secret ): void {
		self::$current = array(
			'request_id' => $request_id,
			'command'    => $command,
			'secret'     => $secret,
		);
	}

	/**
	 * Olvida el comando actual.
	 */
	public static function clear(): void {
		self::$current = null;
	}

	/**
	 * `request_id` del comando ('' fuera de un comando).
	 */
	public static function request_id(): string {
		return self::$current['request_id'] ?? '';
	}

	/**
	 * Secreto con el que el hub firmó el comando ('' fuera de un comando).
	 */
	public static function signing_secret(): string {
		return self::$current['secret'] ?? '';
	}
}
