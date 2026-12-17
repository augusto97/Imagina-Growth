<?php
/**
 * `customer.set_tier` (docs/api-connector.md §6, Fase 3).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;

/**
 * Nivel VIP del cliente: metas `igr_tier` e `igr_tier_name` y, si viene `role`, ese rol
 * además de los que ya tiene (para precios por rol). Quita el rol del nivel anterior
 * (`igr_tier_role`). Nunca toca roles con permisos: si el rol existe y da más que `read`,
 * o el usuario es administrador o gestor de la tienda, el rol no se cambia.
 *
 * Un rol que no existe se crea solo con `read` y con el prefijo `igr_` (0.67.0, auditoría
 * G15): así otro plugin que se instale después no le agrega permisos a un rol con su mismo
 * nombre. Como mucho 20 roles creados por el plugin, anotados en `igr_roles` para borrarlos
 * al desinstalar.
 */
final class CustomerSetTier implements Command {

	public const META         = 'igr_tier';
	public const META_NAME    = 'igr_tier_name';
	public const META_ROLE    = 'igr_tier_role';
	public const ROLES_OPTION = 'igr_roles';
	public const MAX_ROLES    = 20;
	private const RESERVED    = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber', 'customer', 'shop_manager' );

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$a    = new Args( $args );
		$ref  = (string) $a->string( 'customer_ref', true, 70, '/^wc:[1-9]\d*$/' );
		$key  = $a->string( 'tier_key', false, 64, '/^[A-Za-z0-9_-]+$/' );
		$name = $a->string( 'tier_name', false, 100 );
		$role = $a->string( 'role', false, 60, '/^[a-z0-9_-]{2,60}$/' );
		$user = get_user_by( 'id', (int) substr( $ref, 3 ) );
		if ( ! $user instanceof \WP_User ) {
			throw new CommandError( 'not_found', 'No existe ese cliente', 404 );
		}
		if ( null !== $role ) {
			if ( in_array( $role, self::RESERVED, true ) ) {
				throw new CommandError( 'role_not_allowed', 'Ese rol tiene permisos: no se asigna desde Imagina Growth', 422 );
			}
			$role = self::safe_role( $role, (string) ( $name ?? $role ) );
		}
		if ( null === $key ) {
			delete_user_meta( $user->ID, self::META );
			delete_user_meta( $user->ID, self::META_NAME );
		} else {
			update_user_meta( $user->ID, self::META, $key );
			update_user_meta( $user->ID, self::META_NAME, sanitize_text_field( (string) ( $name ?? $key ) ) );
		}
		if ( $user->has_cap( 'manage_options' ) || $user->has_cap( 'manage_woocommerce' ) ) {
			return array( 'ok' => true );
		}
		$previous = (string) get_user_meta( $user->ID, self::META_ROLE, true );
		if ( '' !== $previous && $previous !== $role && ! in_array( $previous, self::RESERVED, true ) ) {
			$user->remove_role( $previous );
		}
		if ( null !== $role && null !== $key ) {
			if ( ! in_array( $role, $user->roles, true ) ) {
				$user->add_role( $role );
			}
			update_user_meta( $user->ID, self::META_ROLE, $role );
		} else {
			delete_user_meta( $user->ID, self::META_ROLE );
		}
		return array( 'ok' => true );
	}

	/**
	 * El rol que se asigna: uno que ya existe solo con `read`, o uno nuevo `igr_…` solo con `read`.
	 *
	 * @param string $role Rol que pidió el hub.
	 * @param string $name Nombre visible si hay que crearlo.
	 * @throws CommandError Si el rol da más permisos o ya hay 20 roles del plugin.
	 */
	private static function safe_role( string $role, string $name ): string {
		$own = str_starts_with( $role, 'igr_' ) ? $role : substr( 'igr_' . $role, 0, 64 );
		foreach ( array_unique( array( $role, $own ) ) as $candidate ) {
			$existing = get_role( $candidate );
			if ( null === $existing ) {
				continue;
			}
			foreach ( (array) $existing->capabilities as $cap => $granted ) {
				if ( $granted && ! in_array( $cap, array( 'read', 'level_0' ), true ) ) {
					throw new CommandError( 'role_not_allowed', 'Ese rol tiene permisos: no se asigna desde Imagina Growth', 422 );
				}
			}
			return $candidate;
		}
		$created = self::created_roles();
		if ( count( $created ) >= self::MAX_ROLES ) {
			throw new CommandError( 'role_not_allowed', 'Ya hay 20 roles de Imagina Growth en el sitio: usa uno de ellos', 422 );
		}
		add_role( $own, sanitize_text_field( $name ), array( 'read' => true ) );
		if ( null === get_role( $own ) ) {
			throw new CommandError( 'role_not_allowed', 'WordPress no pudo crear el rol', 422 );
		}
		$created[] = $own;
		update_option( self::ROLES_OPTION, array_values( array_unique( $created ) ), false );
		return $own;
	}

	/**
	 * Roles que creó el plugin (para el tope y la desinstalación).
	 *
	 * @return list<string>
	 */
	public static function created_roles(): array {
		$list = get_option( self::ROLES_OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}
}
