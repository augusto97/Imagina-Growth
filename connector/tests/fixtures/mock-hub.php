<?php
/**
 * Hub simulado para pruebas locales del connector (docs/api-connector.md).
 *
 * Uso:
 *   MOCK_HUB_DATA=/tmp/mockhub php -S 127.0.0.1:8090 tests/fixtures/mock-hub.php
 *
 * Implementa el canje del código, la ingesta firmada `/v1/s` (verifica la firma v1 o v2 sobre los bytes
 * comprimidos, con el método, la ruta y la consulta, rechaza un nonce v2 repetido, valida cada evento contra
 * hub/resources/schemas/events y deduplica por event_id),
 * `/v1/s/config`, `/v1/s/catalog/hashes`, `PUT /v1/s/backfill` y `POST /v1/s/privacy/requests`.
 * Del lado del navegador (Fase 1): `/v1/b` (CORS, clave pública, mismo validador; verifica el token
 * de `identify`), `GET /p/{pk}/widgets.json` y `POST /p/{pk}/surveys/{id}/answers` (token de igrOrder).
 * Fase 3 (§5.5 y §8.3): `widgets.json` con widgets de captación, `visitor.json`, `widgets/{id}/submit`
 * (cupón, premio de la ruleta y productos del quiz), `reco`, `watch`, `me` (+ `redeem` y `share`),
 * `reviews` (+ `badges`), `points`, `banner` y `POST /v1/s/wallet/redeem` (crea el cupón en el sitio con
 * `coupon.create` firmado antes de responder, como el hub).
 * 0.21.0 (docs/diseno/chat-web.md §4): el chat de la web (`POST /p/{pk}/chat/messages`, `GET …/chat/messages` y
 * `POST …/chat/contact`) con las mismas formas que el hub, una respuesta de prueba del agente (`chat.reply` en `/_config`;
 * `null` la apaga) y `POST /_chat/reply {text, name}` para que «una persona» responda la última conversación. Como el hub,
 * `widgets.json` no trae `web_chat` si el sitio informó un plugin anterior a 0.1.6.
 * 0.26.0 (chat-web.md §7): `POST /_chat/reply` acepta `options` ([{n, title}]), `cards` y `close: true` (cierra la
 * conversación); la consulta trae `rated` y `known`, y `POST …/chat/rating {chat_token, score}` responde como el hub.
 * 0.30.0: el cupón del envío trae `expires_in` (segundos) y `POST /p/{pk}/widgets/{id}/whatsapp {code}` («Recíbelo por
 * WhatsApp») responde 202 y guarda el toque en `wa_claims`.
 * 0.34.0 (W7): `widgets.json` de la página de gracias trae `referral` si la prueba lo pide (`POST /_config {"referral": …}`) y
 * `GET|POST /p/{pk}/referral/order` (token de igrOrder) da el enlace del comprador o guarda el toque en `order_shares`.
 * 0.84.0: con `POST /_config {"slow_coupons": true}` la tienda «no alcanza» a crear el cupón: `submit` y `me/redeem` responden
 * `pending` y `GET /p/{pk}/coupons/{id}` dice cómo va (`slow_coupons: false` lo deja listo; `"failed"`, sin poder crearse).
 * `me` trae `coupons`, y canjear dos veces la misma recompensa devuelve el mismo cupón (`again`). `{"coupons_down": true}`: la
 * tienda no los puede crear y `submit` responde `retry`. `{"address": "pending"|"full"|"copy"}` (§4.3): lo que llega se guarda
 * aparte (202 con `address: pending`, cuenta en `held`), no cabe más (503 `address_pending`) o es una copia de prueba (403
 * `site_copy`); `/v1/s/config` siempre responde y dice cuál. `{"chat_verify": true}`: una conversación nueva pide confirmar que es
 * una persona (429 con `verify`, que se manda de vuelta en `human`).
 * 0.90.0 (chat-web.md §10): con `POST /_config {"chat_check": true}` el agente pide comprobar quién es en vez de contestar: `check` en el
 * envío y la consulta (`v=5`) y `POST …/chat/check`, `…/chat/check/code` y `…/chat/check/end` como el hub. El código es siempre 482913.
 * Guarda agregados en `$MOCK_HUB_DATA/state.json` para que las pruebas los inspeccionen (`GET /_state`).
 * Como el hub, anuncia las versiones de la firma (`signature`, por defecto v1 y v2) y firma `coupon.create` en v2 si
 * el plugin es 0.1.4 o más nuevo. `/_state` cuenta las firmas por versión (`signature_versions`).
 * `POST /_config` reemplaza claves de primer nivel: la respuesta de `/v1/s/config` (`measurement`, `consent`, `plugin`, `early_capture`,
 * `onsite`, `signature`), los widgets (`widgets`), los productos de `reco` (`reco`), el saldo (`wallet_balance`) y lo de la 0.84.0.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

// phpcs:disable -- Herramienta de pruebas fuera de WordPress.

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

use ImaginaGrowth\Connector\Support\Hmac;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

$data_dir = getenv( 'MOCK_HUB_DATA' ) ?: sys_get_temp_dir() . '/igr-mock-hub';
@mkdir( $data_dir, 0777, true );
$state_file = $data_dir . '/state.json';
$base       = 'http://' . ( $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8090' );

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
$body   = (string) file_get_contents( 'php://input' );

$lock = fopen( $data_dir . '/lock', 'c' );
flock( $lock, LOCK_EX );
$state = is_readable( $state_file ) ? json_decode( (string) file_get_contents( $state_file ), true ) : null;
$state = is_array( $state ) ? $state : array(
	'site'         => null,
	'events'       => array(),
	'seen'         => array(),
	'duplicates'   => 0,
	'orders'       => array(),
	'products'     => array(),
	'categories'   => array(),
	'customers'    => 0,
	'refunds'      => array(),
	'schema_errors' => array(),
	'backfill'     => null,
	'batches'      => 0,
	'bad_signatures' => 0,
	'browser'      => array(),
	'browser_batches' => 0,
	'identified'   => array(),
	'bad_tokens'   => 0,
	'survey_answers' => array(),
	'privacy'      => array(),
	'overrides'    => array(),
);
$state += array( 'browser' => array(), 'browser_batches' => 0, 'identified' => array(), 'bad_tokens' => 0, 'survey_answers' => array(), 'privacy' => array(), 'overrides' => array() );
$state += array( 'submits' => array(), 'watches' => array(), 'redeems' => array(), 'shares' => array(), 'wallet_redeems' => array(), 'public_requests' => array(), 'wa_claims' => array(), 'order_shares' => array() );
$state += array( 'quotes' => array() );
$state += array( 'signature_versions' => array(), 'sig_nonces' => array() );
$state += array( 'chats' => array(), 'chat_seq' => 0 );
$state += array( 'late_coupons' => array(), 'held' => 0 );

$respond = static function ( int $status, array $payload ) use ( &$state, $state_file, $lock ): void {
	file_put_contents( $state_file, json_encode( $state ) );
	flock( $lock, LOCK_UN );
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	echo json_encode( $payload, JSON_UNESCAPED_SLASHES );
	exit;
};

// ¿La tienda tarda en crear los cupones? (`slow_coupons`) y el ID con el que se pregunta por cada uno.
$coupons_late = (bool) ( $state['overrides']['slow_coupons'] ?? false );
$cpn_id       = static fn( string $seed ): string => 'cpn_' . strtoupper( substr( hash( 'sha256', $seed ), 0, 26 ) );

// «Tus cupones»: los que la persona canjeó. Mientras la tienda tarda, sin código.
$my_coupons = static function ( string $ref ) use ( &$state, $coupons_late ): array {
	$mine = array_filter( $state['redeems'], static fn( $r ): bool => $r['ref'] === $ref && isset( $r['code'] ) );
	return array_values( array_map( static fn( $r ): array => array(
		'id' => $r['id'], 'code' => $coupons_late ? null : $r['code'], 'description' => '$20.000 de descuento', 'expires_at' => $r['expires_at'],
		'status' => $coupons_late ? 'pending' : 'ready', 'reward_id' => $r['reward_id'],
	), $mine ) );
};
// Lo que responde el canje con ese cupón: el código, o que está en camino.
$redeemed = static fn( array $c ): array => 'ready' === $c['status']
	? array( 'coupon' => array( 'code' => $c['code'], 'description' => $c['description'], 'expires_at' => $c['expires_at'] ) )
	: array( 'pending' => array( 'coupon' => $c['id'] ), 'message' => 'Estamos creando tu cupón. En unos minutos lo ves en «Tus cupones». Si no se puede, tus puntos vuelven solos.' );

// Versiones de la firma que anuncia (y acepta) el hub simulado; se cambian con POST /_config {"signature": {...}}.
$signature_versions = static function () use ( &$state ): array {
	$versions = $state['overrides']['signature']['versions'] ?? array( 1, 2 );
	return is_array( $versions ) ? array_values( array_map( 'intval', $versions ) ) : array( 1, 2 );
};

$verify = static function () use ( &$state, $body, $method, $signature_versions ): bool {
	$site     = $_SERVER['HTTP_X_IGR_SITE'] ?? '';
	$sig      = $_SERVER['HTTP_X_IGR_SIGNATURE'] ?? '';
	$verified = is_array( $state['site'] ) && $site === $state['site']['site_id']
		? Hmac::verify_request( $sig, $method, array( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ), $body, array( $state['site']['secret'] ), in_array( 1, $signature_versions(), true ) )
		: null;
	if ( null !== $verified && 2 === $verified['version'] ) {
		// Como el hub: un nonce v2 vale una sola vez mientras dura la ventana.
		$state['sig_nonces'] = array_filter( $state['sig_nonces'], static fn( int $at ): bool => $at > time() - 600 );
		if ( isset( $state['sig_nonces'][ $verified['nonce'] ] ) ) {
			$verified = null;
		} else {
			$state['sig_nonces'][ $verified['nonce'] ] = time();
		}
	}
	if ( null === $verified ) {
		++$state['bad_signatures'];
		return false;
	}
	$state['signature_versions'][ 'v' . $verified['version'] ] = ( $state['signature_versions'][ 'v' . $verified['version'] ] ?? 0 ) + 1;
	return true;
};

// Desde qué dirección llega (§4.3): `ok`, `pending`, `full` o `copy`. Fuera de `/v1/s` y `/v1/s/config` no se atiende a otra.
$address = (string) ( $state['overrides']['address'] ?? 'ok' );
$at_home = static function () use ( $address, $respond ): void {
	if ( 'copy' === $address ) {
		$respond( 403, array( 'error' => 'site_copy' ) );
	}
	if ( 'ok' !== $address ) {
		header( 'Retry-After: 3600' );
		$respond( 503, array( 'error' => 'address_pending' ) );
	}
};

// Token de igrUser / igrOrder (api-connector.md §7.1): base64url(JSON) "." hex(HMAC-SHA256).
$token = static function ( ?string $token ) use ( &$state ): ?array {
	if ( ! is_array( $state['site'] ) || ! is_string( $token ) || 1 !== preg_match( '/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/', $token, $m ) ) {
		return null;
	}
	if ( ! hash_equals( hash_hmac( 'sha256', $m[1], $state['site']['secret'] ), $m[2] ) ) {
		return null;
	}
	$data = json_decode( (string) base64_decode( strtr( $m[1], '-_', '+/' ), true ), true );
	if ( ! is_array( $data ) || ( $data['site'] ?? null ) !== $state['site']['site_id'] || ! is_int( $data['exp'] ?? null ) || $data['exp'] < time() ) {
		return null;
	}
	return $data;
};

// Esquemas compartidos con el hub.
$schemas   = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
$validator = new Validator();
$validator->resolver()->registerPrefix( 'https://growth.imagina.cloud/schemas/events/', $schemas );
$validate = static function ( object $wire, array $event ) use ( $validator, $schemas ): ?string {
	$env = $validator->validate( $wire, 'https://growth.imagina.cloud/schemas/events/_envelope.json' );
	if ( ! $env->isValid() ) {
		return 'envelope: ' . json_encode( ( new ErrorFormatter() )->format( $env->error(), true ), JSON_UNESCAPED_UNICODE );
	}
	$name   = (string) $event['event'];
	$schema = str_starts_with( $name, 'custom.' ) ? 'custom' : $name;
	if ( ! is_readable( $schemas . '/' . $schema . '.json' ) ) {
		return 'unknown_event';
	}
	$props = $validator->validate( $wire->properties, 'https://growth.imagina.cloud/schemas/events/' . $schema . '.json' );
	return $props->isValid() ? null : 'properties: ' . json_encode( ( new ErrorFormatter() )->format( $props->error(), true ), JSON_UNESCAPED_UNICODE );
};

// CORS de los endpoints públicos (el navegador llama desde el dominio del sitio).
$public = '/v1/b' === $path || str_starts_with( (string) $path, '/p/' );
if ( $public ) {
	header( 'Access-Control-Allow-Origin: ' . ( $_SERVER['HTTP_ORIGIN'] ?? '*' ) );
	header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
	header( 'Access-Control-Allow-Headers: Content-Type' );
	header( 'Vary: Origin' );
	if ( 'OPTIONS' === $method ) {
		flock( $lock, LOCK_UN );
		http_response_code( 204 );
		exit;
	}
}

if ( 'POST' === $method && '/_config' === $path ) {
	$state['overrides'] = array_merge( $state['overrides'], (array) json_decode( $body, true ) );
	$respond( 200, $state['overrides'] );
}

if ( 'GET' === $method && '/_state' === $path ) {
	$copy = $state;
	unset( $copy['seen'] );
	$copy['orders_by_status'] = array();
	foreach ( $state['orders'] as $order ) {
		$s = $order['status'];
		$copy['orders_by_status'][ $s ]['count'] = ( $copy['orders_by_status'][ $s ]['count'] ?? 0 ) + 1;
		$cents = (int) round( (float) $order['total'] * 100 );
		$copy['orders_by_status'][ $s ]['cents'] = ( $copy['orders_by_status'][ $s ]['cents'] ?? 0 ) + $cents;
	}
	ksort( $copy['orders_by_status'] );
	$copy['orders']   = count( $state['orders'] );
	$copy['products'] = count( $state['products'] );
	$respond( 200, $copy );
}

if ( 'POST' === $method && '/_reset' === $path ) {
	$state = null;
	@unlink( $state_file );
	flock( $lock, LOCK_UN );
	http_response_code( 204 );
	exit;
}

if ( 'POST' === $method && '/api/connect/exchange' === $path ) {
	$req = json_decode( $body, true );
	if ( ! is_array( $req ) || 1 !== preg_match( '/^IGR-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/', (string) ( $req['code'] ?? '' ) ) ) {
		$respond( 422, array( 'error' => 'invalid_code' ) );
	}
	$alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
	$ulid     = '';
	for ( $i = 0; $i < 26; $i++ ) {
		$ulid .= $alphabet[ random_int( 0, 31 ) ];
	}
	$ulid[0]       = '0';
	$state['site'] = array(
		'site_id'    => 'st_' . $ulid,
		'public_key' => 'pk_' . bin2hex( random_bytes( 16 ) ),
		'secret'     => 'sk_' . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ),
		'request'    => array_diff_key( $req, array( 'code' => 1 ) ),
	);
	$respond(
		200,
		array(
			'site_id'    => $state['site']['site_id'],
			'public_key' => $state['site']['public_key'],
			'secret'     => $state['site']['secret'],
			'workspace'  => array( 'id' => 'ws_01JD3QF0A1B2C3D4E5F6G7H8J9', 'name' => 'Tienda de prueba', 'country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP' ),
			'endpoints'  => array(
				'ingest_server'  => $base . '/v1/s',
				'ingest_browser' => $base . '/v1/b',
				'api'            => $base . '/',
			),
			'signature'  => array( 'versions' => $signature_versions() ),
		)
	);
}

if ( 'POST' === $method && '/v1/s' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	$raw = 'gzip' === ( $_SERVER['HTTP_CONTENT_ENCODING'] ?? '' ) ? gzdecode( $body ) : $body;
	$req  = json_decode( (string) $raw, true );
	$wire = json_decode( (string) $raw ); // Como el hub: objetos, así {} no se confunde con [].
	if ( ! is_array( $req ) || ! is_array( $req['events'] ?? null ) || count( $req['events'] ) > 500 ) {
		$respond( 400, array( 'error' => 'bad_batch' ) );
	}
	if ( 'copy' === $address ) {
		$respond( 403, array( 'error' => 'site_copy' ) );
	}
	if ( 'full' === $address ) {
		header( 'Retry-After: 900' );
		$respond( 503, array( 'error' => 'address_pending' ) );
	}
	++$state['batches'];
	if ( 'pending' === $address ) {
		$state['held'] += count( $req['events'] );
		$respond( 202, array( 'accepted' => count( $req['events'] ), 'rejected' => array(), 'address' => 'pending' ) );
	}
	$schemas   = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
	$validator = new Validator();
	$validator->resolver()->registerPrefix( 'https://growth.imagina.cloud/schemas/events/', $schemas );
	$rejected  = array();
	$accepted  = 0;
	foreach ( $req['events'] as $index => $event ) {
		$event_id = (string) ( $event['event_id'] ?? '' );
		$env      = $validator->validate( $wire->events[ $index ], 'https://growth.imagina.cloud/schemas/events/_envelope.json' );
		if ( ! $env->isValid() ) {
			$rejected[]                = array( 'event_id' => $event_id, 'reason' => 'envelope' );
			$state['schema_errors'][] = array( 'event' => $event['event'] ?? '?', 'where' => 'envelope', 'error' => json_encode( ( new ErrorFormatter() )->format( $env->error(), true ), JSON_UNESCAPED_UNICODE ) );
			continue;
		}
		if ( ( $event['source']['site_id'] ?? '' ) !== $state['site']['site_id'] ) {
			$rejected[] = array( 'event_id' => $event_id, 'reason' => 'site_mismatch' );
			continue;
		}
		$name   = (string) $event['event'];
		$schema = str_starts_with( $name, 'custom.' ) ? 'custom' : $name;
		if ( ! is_readable( $schemas . '/' . $schema . '.json' ) ) {
			$rejected[] = array( 'event_id' => $event_id, 'reason' => 'unknown_event' );
			continue;
		}
		$props = $validator->validate( $wire->events[ $index ]->properties, 'https://growth.imagina.cloud/schemas/events/' . $schema . '.json' );
		if ( ! $props->isValid() ) {
			$state['schema_errors'][] = array( 'event' => $name, 'event_id' => $event_id, 'where' => 'properties', 'error' => json_encode( ( new ErrorFormatter() )->format( $props->error(), true ), JSON_UNESCAPED_UNICODE ) );
		}
		if ( isset( $state['seen'][ $event_id ] ) ) {
			++$state['duplicates'];
			++$accepted;
			continue;
		}
		$state['seen'][ $event_id ]  = 1;
		$state['events'][ $name ]    = ( $state['events'][ $name ] ?? 0 ) + 1;
		$p                           = $event['properties'];
		if ( isset( $p['order'] ) && is_array( $p['order'] ) ) {
			$o    = $p['order'];
			$prev = $state['orders'][ $o['order_id'] ] ?? null;
			if ( null === $prev || (string) ( $o['modified_at'] ?? '' ) >= (string) $prev['modified_at'] ) {
				$state['orders'][ $o['order_id'] ] = array( 'status' => $o['status'], 'total' => $o['totals']['total'], 'modified_at' => (string) ( $o['modified_at'] ?? '' ) );
			}
		}
		if ( 'catalog.product_upserted' === $name ) {
			$state['products'][ $p['product_id'] ] = $p['hash'];
		} elseif ( 'catalog.product_deleted' === $name ) {
			unset( $state['products'][ $p['product_id'] ] );
		} elseif ( 'catalog.category_upserted' === $name ) {
			ksort( $p );
			$state['categories'][ $p['category_id'] ] = substr( hash( 'sha256', json_encode( $p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION ) ), 0, 32 );
		} elseif ( 'customer.registered' === $name ) {
			++$state['customers'];
		} elseif ( 'order.refunded' === $name ) {
			$state['refunds'][ $p['refund_id'] ] = $p['amount'];
		}
		++$accepted;
	}
	$state['schema_errors'] = array_slice( $state['schema_errors'], -200 );
	$respond( 202, array( 'accepted' => $accepted, 'rejected' => $rejected ) );
}

if ( 'GET' === $method && '/v1/s/config' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	if ( isset( $_GET['plugin_version'] ) && 1 === preg_match( '/^\d+\.\d+\.\d+$/', (string) $_GET['plugin_version'] ) ) {
		$state['site']['request']['plugin_version'] = (string) $_GET['plugin_version'];
	}
	$respond(
		200,
		array(
			'site_id'            => $state['site']['site_id'],
			'address'            => array(
				'status'     => 'full' === $address ? 'pending' : $address,
				'url'        => rtrim( (string) strstr( (string) ( $state['site']['request']['rest_url'] ?? '' ), '/wp-json', true ), '/' ),
				'answer_url' => $base . '/w/ws_01JD3QF0A1B2C3D4E5F6G7H8J9/sitios/' . $state['site']['site_id'],
			),
			'workspace'          => array( 'id' => 'ws_01JD3QF0A1B2C3D4E5F6G7H8J9', 'name' => 'Tienda de prueba', 'country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP', 'locale' => 'es-CO' ),
			'settings'           => array(
				'paid_statuses'     => array( 'processing', 'completed' ),
				'cod_gateways'      => array( 'cod' ),
				'cod_paid_statuses' => array( 'completed' ),
				'offline_gateways'  => array( 'bacs', 'cheque', 'cod' ),
				'excluded_roles'    => array( 'administrator', 'shop_manager' ),
				'backfill_months'   => 24,
				'early_capture'     => (bool) ( $state['overrides']['early_capture'] ?? false ),
			),
			'consent'            => $state['overrides']['consent'] ?? array(
				'mode'               => 'auto',
				'privacy_policy_url' => null,
				'texts'              => array(
					array( 'kind' => 'marketing_consent', 'channel' => 'whatsapp', 'version' => 'v1', 'label' => 'Quiero recibir ofertas por WhatsApp. Puedo darme de baja cuando quiera.' ),
					array( 'kind' => 'marketing_consent', 'channel' => 'email', 'version' => 'v1', 'label' => 'Quiero recibir ofertas por correo. Puedo darme de baja cuando quiera.' ),
				),
			),
			'measurement'        => $state['overrides']['measurement'] ?? array( 'mode' => 'server_only', 'pixels' => new stdClass() ),
			'onsite'             => $state['overrides']['onsite'] ?? array( 'loyalty' => true, 'wallet' => true, 'product_watch' => true ),
			// 0.91.0: apagados, como en un negocio nuevo; se prenden con `POST /_config {"help": {…}}`.
			'help'               => $state['overrides']['help'] ?? array( 'page' => null, 'form' => null ),
			'min_plugin_version' => '0.1.0',
			'plugin'             => $state['overrides']['plugin'] ?? array(
				'min_version'    => '0.1.0',
				'latest_version' => '0.1.16',
				'download_url'   => 'http://' . ( $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8090' ) . '/downloads/imagina-growth-connector.zip',
				'status'         => 'current',
			),
			'signature'          => array( 'versions' => $signature_versions() ),
		)
	);
}

if ( 'GET' === $method && '/v1/s/catalog/hashes' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	$at_home();
	$type  = $_GET['type'] ?? 'product';
	$map   = 'category' === $type ? $state['categories'] : $state['products'];
	$items = array();
	foreach ( $map as $id => $hash ) {
		$items[] = array( 'id' => (string) $id, 'hash' => $hash );
	}
	$respond( 200, array( 'items' => $items, 'next_cursor' => null ) );
}

if ( 'PUT' === $method && '/v1/s/backfill' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	$at_home();
	$state['backfill'] = json_decode( $body, true );
	$respond( 200, array( 'ok' => true ) );
}

if ( 'POST' === $method && '/v1/s/privacy/requests' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	$at_home();
	$req = json_decode( $body, true );
	if ( ! is_array( $req ) || ! in_array( $req['kind'] ?? '', array( 'access', 'delete' ), true ) || ! filter_var( $req['email'] ?? '', FILTER_VALIDATE_EMAIL ) ) {
		$respond( 422, array( 'error' => 'invalid' ) );
	}
	$id                 = 'dr_' . strtoupper( bin2hex( random_bytes( 8 ) ) );
	$state['privacy'][] = array( 'request_id' => $id, 'kind' => $req['kind'], 'email_hash' => hash( 'sha256', strtolower( $req['email'] ) ), 'wp_request_id' => $req['wp_request_id'] ?? null );
	$respond( 202, array( 'request_id' => $id, 'status' => 'pending', 'due_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 15 * 86400 ) ) );
}

// Ingesta del navegador (api-connector.md §4.2): text/plain con {"k": "pk_…", "events": [...]}, ≤ 20 eventos.
if ( 'POST' === $method && '/v1/b' === $path ) {
	$req  = json_decode( $body, true );
	$wire = json_decode( $body );
	if ( ! is_array( $req ) || ! is_array( $req['events'] ?? null ) || count( $req['events'] ) > 20 ) {
		$respond( 400, array( 'error' => 'bad_batch' ) );
	}
	if ( ! is_array( $state['site'] ) || ( $req['k'] ?? '' ) !== $state['site']['public_key'] ) {
		$respond( 401, array( 'error' => 'unknown_key' ) );
	}
	++$state['browser_batches'];
	$rejected = array();
	$accepted = 0;
	foreach ( $req['events'] as $index => $event ) {
		$event_id = (string) ( $event['event_id'] ?? '' );
		$error    = $validate( $wire->events[ $index ], $event );
		if ( null === $error && 'browser' !== ( $event['source']['type'] ?? '' ) ) {
			$error = 'source_type';
		}
		if ( null === $error && ( $event['source']['site_id'] ?? '' ) !== $state['site']['site_id'] ) {
			$error = 'site_mismatch';
		}
		if ( null !== $error ) {
			$rejected[]               = array( 'event_id' => $event_id, 'reason' => strtok( $error, ':' ) );
			$state['schema_errors'][] = array( 'event' => $event['event'] ?? '?', 'event_id' => $event_id, 'where' => 'browser', 'error' => $error );
			continue;
		}
		if ( isset( $state['seen'][ $event_id ] ) ) {
			++$state['duplicates'];
			++$accepted;
			continue;
		}
		$state['seen'][ $event_id ] = 1;
		$name                       = (string) $event['event'];
		$state['events'][ $name ]   = ( $state['events'][ $name ] ?? 0 ) + 1;
		if ( 'identify' === $name && isset( $event['properties']['token'] ) ) {
			$payload = $token( $event['properties']['token'] );
			if ( null === $payload ) {
				++$state['bad_tokens'];
			} else {
				$state['identified'][] = array( 'anonymous_id' => $event['identity']['anonymous_id'] ?? null, 'ref' => $payload['ref'] ?? null );
			}
		}
		$state['browser'][] = $event;
		++$accepted;
	}
	$state['browser']       = array_slice( $state['browser'], -300 );
	$state['schema_errors'] = array_slice( $state['schema_errors'], -200 );
	$respond( 202, array( 'accepted' => $accepted, 'rejected' => $rejected ) );
}

// Widgets activos (api-connector.md §8.1).
if ( 'GET' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/widgets\.json$#', (string) $path, $m ) ) {
	if ( ! is_array( $state['site'] ) || $m[1] !== $state['site']['public_key'] ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	header( 'Cache-Control: public, max-age=300' );
	$widgets = $state['overrides']['widgets'] ?? array(
		array(
			'id'          => 'sv_01JD3QH0SURVEY0000000000',
			'kind'        => 'hdyhau_survey',
			'slot'        => 'thankyou',
			'title'       => 'Una pregunta rápida',
			'question'    => '¿Cómo nos conociste?',
			'options'     => array(
				array( 'key' => 'instagram', 'label' => 'Instagram' ),
				array( 'key' => 'google', 'label' => 'Google' ),
				array( 'key' => 'recomendacion', 'label' => 'Me lo recomendaron' ),
			),
			'allow_other' => true,
			'other_label' => 'Otro',
			'thanks'      => '¡Gracias por contarnos!',
		),
	);
	$type = (string) ( $_GET['page_type'] ?? '' );
	// Como el hub (chat-web.md §3.5): el paquete del chat llega con el plugin 0.1.6.
	$chat = version_compare( (string) ( $state['site']['request']['plugin_version'] ?? '0' ), '0.1.6', '>=' );
	$keep = static fn( array $w ): bool => ( 'thankyou' !== ( $w['slot'] ?? '' ) || 'thankyou' === $type )
		&& ( 'web_chat' !== ( $w['kind'] ?? '' ) || $chat )
		&& ( empty( $w['targeting']['page_types'] ) || in_array( $type, $w['targeting']['page_types'], true ) );
	$respond(
		200,
		array_filter(
			array(
				'widgets'  => array_values( array_filter( $widgets, $keep ) ),
				// Propuesta: los textos de consentimiento para los slots que no son widgets («avísame»).
				'consents' => array( array( 'channel' => 'email', 'label' => 'Quiero recibir ofertas por correo. Puedo darme de baja cuando quiera.', 'version' => 'v1' ) ),
				// El botón de recompensas (0.30.0, W6): solo si la prueba lo pide, como el hub con el botón encendido.
				'rewards'  => $state['overrides']['rewards'] ?? null,
				// La invitación a referir en la página de gracias (0.34.0, W7): solo ahí y si la prueba la pide.
				'referral' => 'thankyou' === $type ? ( $state['overrides']['referral'] ?? null ) : null,
			),
			static fn( $v ): bool => null !== $v
		)
	);
}

// Respuesta de la encuesta (api-connector.md §8.2).
if ( 'POST' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/surveys/([A-Za-z0-9_]+)/answers$#', (string) $path, $m ) ) {
	if ( ! is_array( $state['site'] ) || $m[1] !== $state['site']['public_key'] ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	$req     = json_decode( $body, true );
	$payload = $token( is_array( $req ) ? ( $req['order_token'] ?? null ) : null );
	$options = array( 'instagram', 'google', 'recomendacion', 'otro' );
	if ( null === $payload || ! isset( $payload['order'] ) || ! in_array( $req['answer'] ?? '', $options, true ) ) {
		++$state['bad_tokens'];
		$respond( 422, array( 'error' => 'invalid' ) );
	}
	foreach ( $state['survey_answers'] as $answer ) {
		if ( $answer['order_id'] === $payload['order'] ) {
			$respond( 409, array( 'error' => 'already_answered' ) );
		}
	}
	$state['survey_answers'][] = array( 'survey_id' => $m[2], 'order_id' => $payload['order'], 'answer' => $req['answer'], 'other' => $req['other'] ?? null, 'anonymous_id' => $req['anonymous_id'] ?? null );
	$respond( 202, array( 'ok' => true ) );
}


// Invitar a referir en la página de gracias (0.34.0, W7, api-connector.md §8.3): el enlace del comprador del pedido.
if ( 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/referral/order$#', (string) $path, $m ) && in_array( $method, array( 'GET', 'POST' ), true ) ) {
	if ( ! is_array( $state['site'] ) || $m[1] !== $state['site']['public_key'] ) {
		$respond( 404, array( 'error' => 'unknown_site' ) );
	}
	$req     = 'POST' === $method ? (array) json_decode( $body, true ) : $_GET;
	$payload = $token( is_string( $req['t'] ?? null ) ? $req['t'] : null );
	if ( null === $payload || ! isset( $payload['order'] ) ) {
		$respond( 401, array( 'error' => 'invalid_token' ) );
	}
	if ( 'POST' === $method ) {
		$state['order_shares'][] = array( 'order_id' => $payload['order'], 'channel' => $req['channel'] ?? null );
		$respond( 202, array( 'ok' => true ) );
	}
	$link = 'https://tienda.co/?ref=ANA7K2';
	$respond(
		200,
		array(
			'code'            => 'ANA7K2',
			'link'            => $link,
			'share_text'      => '¡Hola! Te regalo 10% en tu primera compra en Tienda. Entra aquí: ' . $link,
			'friend_reward'   => '10% en su primera compra',
			'referrer_reward' => '$ 20.000 de saldo a favor',
		)
	);
}

// ---------------------------------------------------------------- Fase 3 (api-connector.md §5.5 y §8.3)

$pk_ok = static function ( string $pk ) use ( &$state ): bool {
	return is_array( $state['site'] ) && $pk === $state['site']['public_key'];
};
$public_body = static function () use ( $body ): array {
	$req = json_decode( $body, true );
	return is_array( $req ) ? $req : array();
};
$log_public = static function ( string $what ) use ( &$state ): void {
	$state['public_requests'][] = array( 'path' => $what, 'query' => $_GET );
	$state['public_requests']   = array_slice( $state['public_requests'], -100 );
};
$user_ref = static function ( ?string $tok ) use ( $token ): ?string {
	$p = $token( $tok );
	return is_array( $p ) && isset( $p['ref'] ) ? (string) $p['ref'] : null;
};
$fixture_products = static function () use ( &$state ): array {
	return $state['overrides']['reco'] ?? array(
		array( 'id' => '1', 'name' => 'Producto recomendado', 'price' => '150000.00', 'regular_price' => '150000.00', 'sale_price' => null, 'currency' => 'COP', 'image' => null, 'url' => 'http://127.0.0.1:8080/', 'rating_avg' => 4.5, 'rating_count' => 12, 'quick_add' => true ),
	);
};

if ( 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/(visitor\.json|reco|points|program|banner|me|reviews|reviews/badges)$#', (string) $path, $m ) && 'GET' === $method ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	$log_public( $m[2] );
	switch ( $m[2] ) {
		case 'visitor.json':
			header( 'Cache-Control: private, no-store' );
			$aid  = (string) ( $_GET['aid'] ?? '' );
			$subs = array( 'email' => false, 'whatsapp' => false );
			$known = false;
			foreach ( $state['submits'] as $sub ) {
				if ( '' !== $aid && $sub['anonymous_id'] === $aid ) {
					$known = true;
					foreach ( (array) $sub['consents'] as $ch => $on ) {
						$subs[ $ch ] = $subs[ $ch ] || (bool) $on;
					}
				}
			}
			$views     = count( array_filter( $state['browser'], static fn( $e ): bool => '' !== $aid && 'page.viewed' === $e['event'] && ( $e['identity']['anonymous_id'] ?? '' ) === $aid ) );
			$returning = $views > 1;
			$respond( 200, array( 'known' => $known, 'returning' => $returning, 'subscribed' => $subs, 'country' => 'CO', 'segments' => array() ) );
		case 'reco':
			header( 'Cache-Control: ' . ( in_array( $_GET['kind'] ?? '', array( 'para_ti', 'recently_viewed', 'complete_cart' ), true ) ? 'private' : 'public' ) . ', max-age=60' );
			$limit = max( 1, min( 12, (int) ( $_GET['limit'] ?? 4 ) ) );
			$respond( 200, array( 'kind' => (string) ( $_GET['kind'] ?? 'trending' ), 'products' => array_slice( $fixture_products(), 0, $limit ), 'fallback' => false ) );
		case 'points':
			header( 'Cache-Control: public, max-age=300' );
			$base   = (float) ( $_GET['price'] ?? $_GET['cart_total'] ?? 0 );
			$points = (int) floor( $base / 1000 );
			$respond( 200, array( 'points' => $points, 'label' => $points > 0 ? 'Gana ' . $points . ' Puntos Prueba' : null ) );
		case 'program':
			header( 'Cache-Control: public, max-age=300' );
			$respond(
				200,
				array(
					'active'        => true,
					'currency_name' => 'Puntos Prueba',
					'explainer'     => array(
						'title'    => 'Así funciona Puntos Prueba',
						'intro'    => 'Ganas Puntos Prueba con cada compra y los cambias por descuentos.',
						'sections' => array(
							array( 'key' => 'earn', 'title' => 'Cómo ganar', 'items' => array( '1 Punto Prueba por cada $1.000 que compras.', '100 Puntos Prueba por crear tu cuenta.' ) ),
							array( 'key' => 'redeem', 'title' => 'Cómo canjear', 'items' => array( '$20.000 de descuento por 500 Puntos Prueba.' ) ),
						),
					),
					'tiers'         => array( array( 'name' => 'Plata', 'benefits' => array( 'Envío gratis' ) ) ),
					'rewards'       => array( array( 'id' => 'rw_01JF0REWARD000000000001', 'name' => '$20.000 de descuento', 'points' => 500, 'kind' => 'coupon_fixed' ) ),
				)
			);
		case 'banner':
			header( 'Cache-Control: private, no-store' );
			$ref = $user_ref( isset( $_GET['token'] ) ? (string) $_GET['token'] : null );
			$respond( 200, array( 'banner' => 'account' === ( $_GET['placement'] ?? '' ) && null !== $ref ? array( 'id' => 'bn_01JF0BANNER0000000000001', 'text' => 'Eres cliente Plata: envío gratis este mes', 'cta' => 'Ver beneficios', 'url' => 'http://127.0.0.1:8080/', 'style' => 'success' ) : null ) );
		case 'me':
			header( 'Cache-Control: private, no-store' );
			$ref = $user_ref( isset( $_GET['token'] ) ? (string) $_GET['token'] : null );
			if ( null === $ref ) {
				$respond( 401, array( 'ok' => false, 'error' => array( 'code' => 'invalid_token' ) ) );
			}
			$spent   = array_sum( array_map( static fn( $r ) => $r['ref'] === $ref ? (int) $r['points'] : 0, $state['redeems'] ) );
			$balance = 1532 - $spent;
			$code    = 'REF' . strtoupper( substr( hash( 'sha256', $ref ), 0, 5 ) );
			$respond(
				200,
				array(
					'program'  => array( 'active' => true, 'currency_name' => 'Puntos Prueba' ),
					'points'   => array( 'balance' => $balance, 'pending' => 282, 'currency_name' => 'Puntos Prueba', 'expiring' => array( 'points' => 120, 'at' => '2026-12-31' ) ),
					'tier'     => array( 'name' => 'Plata', 'next_name' => 'Oro', 'progress_pct' => 64, 'benefits' => array( 'Envío gratis' ) ),
					'wallet'   => array( 'balance' => (string) ( $state['overrides']['wallet_balance'] ?? '35000.00' ), 'currency' => 'COP' ),
					'referral' => array( 'code' => $code, 'link' => 'http://127.0.0.1:8080/?ref=' . $code, 'share_text' => 'Te regalo 10% en la tienda de prueba', 'friend_reward' => '10% en su primera compra', 'referrer_reward' => '500 puntos' ),
					'rewards'  => array(
						array( 'id' => 'rw_01JF0REWARD000000000001', 'name' => '$20.000 de descuento', 'points' => 500, 'kind' => 'coupon_fixed', 'affordable' => $balance >= 500 ),
						array( 'id' => 'rw_01JF0REWARD000000000002', 'name' => 'Kit de brochas', 'points' => 5000, 'kind' => 'product', 'affordable' => $balance >= 5000 ),
					),
					// 0.84.0: los que tiene sin usar y los que están en camino.
					'coupons'  => $my_coupons( $ref ),
					// 0.30.0 (W6): los últimos movimientos y cómo ganar más.
					'history'      => array(
						array( 'date' => '2026-11-28', 'label' => 'Compra #1042', 'points' => 282, 'state' => 'pending' ),
						array( 'date' => '2026-11-02', 'label' => 'Canje: $20.000 de descuento', 'points' => -500, 'state' => 'confirmed' ),
						array( 'date' => '2026-10-15', 'label' => 'Compra #987', 'points' => 1650, 'state' => 'confirmed' ),
					),
					'ways_to_earn' => array( '1 Punto Prueba por cada $1.000 que compras.', '100 Puntos Prueba por crear tu cuenta.' ),
				)
			);
		case 'reviews':
			header( 'Cache-Control: public, max-age=300' );
			$page  = max( 1, (int) ( $_GET['page'] ?? 1 ) );
			$media = array( array( 'url' => 'http://127.0.0.1:8090/_media/1.svg', 'type' => 'image', 'thumb' => 'http://127.0.0.1:8090/_media/1.svg' ) );
			$all   = array(
				array( 'id' => 'rv_01', 'product_id' => '88', 'rating' => 5, 'title' => 'Excelente cubrimiento', 'body' => 'Con una mano quedó perfecta.', 'author' => 'Ana R.', 'verified' => true, 'media' => $media, 'created_at' => '2026-11-01T10:00:00Z', 'reply' => '¡Gracias, Ana!' ),
				array( 'id' => 'rv_02', 'product_id' => '88', 'rating' => 4, 'title' => null, 'body' => 'Buena, el color es un poco más claro.', 'author' => 'Luis P.', 'verified' => false, 'media' => array(), 'created_at' => '2026-10-20T10:00:00Z', 'reply' => null ),
			);
			if ( '1' === (string) ( $_GET['with_media'] ?? '0' ) ) {
				$all = array_values( array_filter( $all, static fn( $r ) => array() !== $r['media'] ) );
			}
			$rating = (int) ( $_GET['rating'] ?? 0 );
			if ( $rating >= 1 && $rating <= 5 ) {
				$all = array_values( array_filter( $all, static fn( $r ) => $rating === $r['rating'] ) );
			}
			$product = isset( $_GET['product_id'] ) ? (string) $_GET['product_id'] : '';
			// 0.34.0 (W10): «Lo que dicen los clientes» (solo la primera página de un producto) y «Escribir reseña».
			$ai = '' !== $product && 1 === $page
				? array( 'text' => 'Los clientes destacan que cubre bien con una mano.', 'positives' => array( 'Cubre en una mano' ), 'negatives' => array( 'El color es un poco más claro' ), 'count' => 23, 'updated_at' => '2026-11-02T04:23:00+00:00' )
				: null;
			$respond(
				200,
				array(
					'summary'    => array( 'avg' => 4.8, 'count' => 23, 'distribution' => array( '5' => 20, '4' => 2, '3' => 1, '2' => 0, '1' => 0 ), 'with_media' => 1 ),
					'ai_summary' => $ai,
					'write_url'  => 'http://127.0.0.1:8090/r/escribir/' . $m[1] . ( '' !== $product ? '?p=' . rawurlencode( $product ) : '' ),
					'reviews'    => 1 === $page ? $all : array(),
					'next_page'  => null,
				)
			);
		case 'reviews/badges':
			header( 'Cache-Control: public, max-age=300' );
			$out = array();
			foreach ( array_filter( explode( ',', (string) ( $_GET['product_ids'] ?? '' ) ) ) as $pid ) {
				$out[ $pid ] = array( 'avg' => 4.8, 'count' => 23 );
			}
			$respond( 200, $out );
	}
}

if ( 'GET' === $method && str_starts_with( (string) $path, '/_media/' ) ) {
	flock( $lock, LOCK_UN );
	header( 'Content-Type: image/svg+xml' );
	echo '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="300"><rect width="300" height="300" fill="#2563eb"/></svg>';
	exit;
}

// Envío de un widget: crea o une el contacto (aquí, solo lo guarda), cupón único, premio y productos.
if ( 'POST' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/widgets/([A-Za-z0-9_-]+)/submit$#', (string) $path, $m ) ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	$req    = $public_body();
	$widget = null;
	foreach ( (array) ( $state['overrides']['widgets'] ?? array() ) as $w ) {
		if ( ( $w['id'] ?? '' ) === $m[2] ) {
			$widget = $w;
		}
	}
	if ( null === $widget ) {
		$respond( 404, array( 'error' => 'unknown_widget' ) );
	}
	$fields  = is_array( $req['fields'] ?? null ) ? $req['fields'] : array();
	$errors  = array();
	$content = $widget['content'] ?? array();
	foreach ( (array) ( $content['fields'] ?? array() ) as $f ) {
		$v = trim( (string) ( $fields[ $f['key'] ] ?? '' ) );
		if ( ! empty( $f['required'] ) && '' === $v ) {
			$errors[ $f['key'] ] = array( 'Este dato es obligatorio.' );
		} elseif ( 'phone' === $f['key'] && '' !== $v && strlen( preg_replace( '/\D/', '', $v ) ) < 10 ) {
			$errors[ $f['key'] ] = array( 'Escribe un celular colombiano de 10 dígitos.' );
		} elseif ( 'email' === $f['key'] && '' !== $v && ! filter_var( $v, FILTER_VALIDATE_EMAIL ) ) {
			$errors[ $f['key'] ] = array( 'Escribe un correo válido.' );
		}
	}
	if ( array() !== $errors ) {
		$respond( 422, array( 'ok' => false, 'message' => 'Revisa los datos e inténtalo de nuevo.', 'errors' => $errors ) );
	}
	$contact = strtolower( (string) ( $fields['email'] ?? '' ) ) . preg_replace( '/\D/', '', (string) ( $fields['phone'] ?? '' ) );
	// Como el hub (0.78.0): repetir el envío muestra el mismo cupón; el código de abajo sale del contacto.
	$state['submits'][] = array(
		'widget_id'     => $m[2],
		'kind'          => $widget['kind'],
		'variant'       => $req['variant'] ?? null,
		'step'          => $req['step'] ?? null,
		'anonymous_id'  => $req['anonymous_id'] ?? null,
		'page_url'      => $req['page_url'] ?? null,
		'contact'       => $contact,
		'fields'        => array_keys( $fields ),
		'consents'      => $req['consents'] ?? array(),
		'answers'       => $req['answers'] ?? null,
		'referral_code' => $req['referral_code'] ?? null,
	);
	$step = (int) ( $req['step'] ?? 1 );
	$out  = array( 'ok' => true, 'double_opt_in' => false );
	if ( 'two_step' === $widget['kind'] && 1 === $step ) {
		$out['next_step'] = 2;
	}
	if ( in_array( $widget['kind'], array( 'popup', 'embedded_form', 'spin_wheel', 'two_step', 'referral_welcome', 'bar', 'teaser' ), true ) && '' !== $contact && 1 === $step ) {
		$out['coupon'] = array( 'code' => 'BIENV-' . strtoupper( substr( hash( 'sha256', $contact . $m[2] ), 0, 6 ) ), 'description' => '10% en tu primera compra', 'expires_at' => gmdate( 'Y-m-d', time() + 14 * 86400 ), 'expires_in' => 14 * 86400 );
	}
	if ( 'spin_wheel' === $widget['kind'] ) {
		$slices       = $content['slices'] ?? array( array( 'key' => '10', 'label' => '10%' ) );
		$prize        = $slices[ min( 1, count( $slices ) - 1 ) ];
		$out['prize'] = array( 'key' => $prize['key'], 'label' => $prize['label'] . ' de descuento' );
	}
	if ( 'quiz' === $widget['kind'] ) {
		$out['message']  = 'Esto es lo que te recomendamos';
		$out['products'] = array_slice( $fixture_products(), 0, 2 );
	}
	// Como el hub (0.84.0): si la tienda no alcanza a crear el cupón, `pending` con su ID y por dónde le llega.
	if ( isset( $out['coupon'] ) && $coupons_late ) {
		$late                           = $cpn_id( $m[2] . $contact );
		$sent_by                        = ! empty( $fields['phone'] ) ? 'whatsapp' : ( ! empty( $fields['email'] ) ? 'email' : null );
		$state['late_coupons'][ $late ] = array( 'coupon' => $out['coupon'], 'success' => (string) ( $content['success'] ?? '¡Listo!' ) );
		$out['pending']                 = array( 'coupon' => $late, 'sent_by' => $sent_by );
		$out['message']                 = array(
			'whatsapp' => 'Estamos creando tu cupón. Te lo enviamos por WhatsApp apenas esté listo.',
			'email'    => 'Estamos creando tu cupón. Te lo enviamos a tu correo apenas esté listo.',
		)[ $sent_by ?? '' ] ?? 'Estamos creando tu cupón. Vuelve en unos minutos, escribe los mismos datos y lo verás aquí.';
		unset( $out['coupon'] );
	}
	// Como el hub (0.84.0): la tienda no lo pudo crear; `retry` deja que el popup le vuelva a salir.
	if ( isset( $out['coupon'] ) && ! empty( $state['overrides']['coupons_down'] ) ) {
		unset( $out['coupon'] );
		$out['retry']   = true;
		$out['message'] = 'Guardamos tus datos, pero no pudimos crear tu cupón. Inténtalo de nuevo en unos minutos.';
	}
	// Como el hub: `message` es el texto de éxito ya resuelto.
	$out['message'] = $out['message'] ?? strtr( (string) ( $content['success'] ?? '¡Listo!' ), array( '{{codigo}}' => $out['coupon']['code'] ?? '', '{{premio}}' => $out['prize']['label'] ?? '' ) );
	$respond( 200, $out );
}

// El cupón que la tienda no alcanzó a crear (0.84.0): el navegador pregunta por él unos segundos más.
if ( 'GET' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/coupons/(cpn_[0-9A-Z]{26})$#', (string) $path, $m ) ) {
	header( 'Cache-Control: private, no-store' );
	$late = $state['late_coupons'][ $m[2] ] ?? null;
	if ( ! $pk_ok( $m[1] ) || null === $late ) {
		$respond( 404, array( 'error' => $pk_ok( $m[1] ) ? 'unknown_coupon' : 'unknown_site' ) );
	}
	if ( $coupons_late ) {
		$respond( 200, array( 'status' => 'failed' === $state['overrides']['slow_coupons'] ? 'failed' : 'pending' ) );
	}
	$respond( 200, array( 'status' => 'ready', 'message' => strtr( $late['success'], array( '{{codigo}}' => $late['coupon']['code'] ) ), 'coupon' => $late['coupon'] ) );
}

// «Recíbelo por WhatsApp» (0.30.0): el hub guarda el código del toque y responde 202; el cupón sale en el chat.
if ( 'POST' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/widgets/([A-Za-z0-9_-]+)/whatsapp$#', (string) $path, $m ) ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'error' => 'unknown_site' ) );
	}
	$req  = $public_body();
	$code = (string) ( $req['code'] ?? '' );
	if ( 1 !== preg_match( '/^W[ACDEFGHJKMNPQRTUVWXY34679]{7}$/', $code ) ) {
		$respond( 422, array( 'error' => 'invalid_code' ) );
	}
	$state['wa_claims'][] = array(
		'widget_id'    => $m[2],
		'code'         => $code,
		'anonymous_id' => $req['anonymous_id'] ?? null,
	);
	$respond( 202, array( 'ok' => true ) );
}

// Cotizador (M18): la definición pública (sin precios si pide el contacto) y el cálculo en el hub.
if ( 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/quotes/(qc_[0-9A-Za-z]{26})(/estimate)?$#', (string) $path, $m ) ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'ok' => false, 'error' => array( 'code' => 'unknown_site' ) ) );
	}
	$calc = $state['overrides']['quote'] ?? null;
	if ( ! is_array( $calc ) || ( $calc['id'] ?? '' ) !== $m[2] ) {
		$respond( 404, array( 'ok' => false, 'error' => array( 'code' => 'unknown_calculator', 'message' => 'Este cotizador no está disponible.' ) ) );
	}
	if ( 'GET' === $method && ! isset( $m[3] ) ) {
		$respond( 200, array( 'ok' => true, 'calculator' => $calc ) );
	}
	if ( 'POST' === $method && isset( $m[3] ) ) {
		$req     = $public_body();
		$answers = is_array( $req['answers'] ?? null ) ? $req['answers'] : array();
		$fields  = is_array( $req['fields'] ?? null ) ? $req['fields'] : array();
		$errors  = array();
		$area    = $answers['area'] ?? null;
		if ( ! is_numeric( $area ) || $area < 5 || $area > 2000 ) {
			$errors['answers.area'] = array( 'Escribe un número entre 5 y 2.000.' );
		}
		$phone = preg_replace( '/\D/', '', (string) ( $fields['phone'] ?? '' ) );
		if ( ! empty( $calc['capture']['required'] ) && strlen( (string) $phone ) < 10 && ! filter_var( (string) ( $fields['email'] ?? '' ), FILTER_VALIDATE_EMAIL ) ) {
			$errors['fields.phone'] = array( 'Escribe tu WhatsApp o tu correo.' );
		}
		if ( array() !== $errors ) {
			$respond( 422, array( 'ok' => false, 'message' => (string) reset( $errors )[0], 'errors' => $errors ) );
		}
		// Como el hub: (50.000 + m² × 12.000) × 1,25 si es esmalte, ± 10 %, redondeado a miles.
		$mid                = ( 50000 + (float) $area * 12000 ) * ( 'esmalte' === ( $answers['tipo'] ?? '' ) ? 1.25 : 1 );
		$min                = floor( $mid * 0.9 / 1000 ) * 1000;
		$max                = ceil( $mid * 1.1 / 1000 ) * 1000;
		$state['quotes'][]  = array(
			'calculator_id' => $m[2],
			'anonymous_id'  => $req['anonymous_id'] ?? null,
			'answers'       => $answers,
			'fields'        => array_keys( array_filter( $fields ) ),
			'consents'      => $req['consents'] ?? array(),
			'utm'           => $req['utm'] ?? array(),
		);
		$fmt                = static fn( float $v ): string => '$' . number_format( $v, 0, ',', '.' );
		$respond(
			200,
			array(
				'ok'       => true,
				'quote_id' => 'qt_01JF0QUOTE000000000000000' . count( $state['quotes'] ),
				'estimate' => array( 'min' => number_format( $min, 2, '.', '' ), 'max' => number_format( $max, 2, '.', '' ), 'currency' => 'COP', 'text' => $fmt( $min ) . ' – ' . $fmt( $max ) . ' COP' ),
				'lines'    => array( array( 'label' => 'Área a pintar (' . $area . ' m²)', 'amount' => number_format( (float) $area * 12000, 2, '.', '' ) ) ),
				'note'     => 'Incluye materiales.',
				'message'  => 'Es un valor estimado. Te contactaremos para confirmar el precio final.',
				'whatsapp' => null,
			)
		);
	}
	$respond( 405, array( 'ok' => false ) );
}

// Chat de la web (docs/diseno/chat-web.md §4): la conversación vive en el estado con su token; solo ese token la lee.
$chat_msg = static function ( array $m ): array {
	return array( 'id' => $m['id'], 'from' => $m['from'], 'name' => $m['name'], 'text' => $m['text'], 'at' => $m['at'] )
		+ array_filter( array( 'options' => $m['options'] ?? array(), 'cards' => $m['cards'] ?? array() ) );
};
$chat_add = static function ( string $token, string $from, ?string $name, string $text, ?string $client_id = null, array $extra = array() ) use ( &$state ): array {
	++$state['chat_seq'];
	$msg = array( 'id' => sprintf( 'msg_%026d', $state['chat_seq'] ), 'from' => $from, 'name' => $name, 'text' => $text, 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'client_id' => $client_id ) + $extra;
	$state['chats'][ $token ]['messages'][] = $msg;
	return $msg;
};

if ( 'POST' === $method && '/_chat/reply' === $path ) {
	$req   = json_decode( $body, true );
	$token = array_key_last( $state['chats'] );
	if ( null === $token ) {
		$respond( 404, array( 'error' => 'no_chat' ) );
	}
	$name                              = (string) ( $req['name'] ?? 'Carlos' );
	$state['chats'][ $token ]['agent'] = array( 'name' => $name, 'kind' => 'person' );
	if ( ! empty( $req['close'] ) ) {
		$state['chats'][ $token ]['status'] = 'closed';
		$state['chats'][ $token ]['rated']  = false;
	}
	$extra = array_filter( array( 'options' => (array) ( $req['options'] ?? array() ), 'cards' => (array) ( $req['cards'] ?? array() ) ) );
	$respond( 200, $chat_msg( $chat_add( (string) $token, 'person', $name, (string) ( $req['text'] ?? 'Hola, te atiende una persona del equipo.' ), null, $extra ) ) );
}

// Comprobar quién es (0.90.0): qué muestra la tarjeta. La misma forma que `ChatChecks::state` del hub.
$chat_check = static function ( ?array $chat ): ?array {
	$check = $chat['check'] ?? null;
	if ( null === $check ) {
		return null;
	}
	if ( 'to' === $check['step'] ) {
		return array( 'step' => 'to', 'via' => array( 'email' ) );
	}
	if ( 'done' === $check['step'] ) {
		return array( 'step' => 'done', 'channel' => 'email', 'to' => $check['to'], 'until' => gmdate( 'Y-m-d\TH:i:sP', $check['until'] ) );
	}
	return array( 'step' => 'code', 'channel' => 'email', 'to' => $check['to'], 'left' => $check['left'], 'expires_in' => max( 0, $check['expires'] - time() ), 'resend_in' => max( 0, $check['sent'] + 30 - time() ), 'via' => array( 'email' ) );
};

if ( 'POST' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/chat/check(/code|/end)?$#', (string) $path, $m ) ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	header( 'Cache-Control: no-store' );
	$req   = $public_body();
	$token = (string) ( $req['chat_token'] ?? '' );
	if ( ! isset( $state['chats'][ $token ] ) ) {
		$respond( 401, array( 'ok' => false, 'error' => 'chat_expired' ) );
	}
	$check = $state['chats'][ $token ]['check'] ?? null;
	$step  = $m[2] ?? '';
	if ( '/end' === $step ) {
		$state['chats'][ $token ]['check'] = null;
		if ( ! empty( $req['leave'] ) ) {
			unset( $state['chats'][ $token ] );
		}
		$respond( 200, array( 'ok' => true, 'check' => null ) );
	}
	if ( null === $check || 'done' === $check['step'] ) {
		$respond( 409, array( 'ok' => false, 'error' => 'not_asked', 'message' => 'Por ahora no podemos mandarte un código. Sigue por aquí y te ayuda una persona.', 'check' => $chat_check( $state['chats'][ $token ] ) ) );
	}
	if ( '' === $step ) {
		$to = empty( $req['again'] ) ? trim( (string) ( $req['to'] ?? '' ) ) : (string) ( $check['typed'] ?? '' );
		if ( ! filter_var( $to, FILTER_VALIDATE_EMAIL ) ) {
			$respond( 422, array( 'ok' => false, 'error' => 'invalid_address', 'message' => 'Escribe tu correo completo, por ejemplo nombre@correo.com.' ) );
		}
		$state['chats'][ $token ]['check'] = array( 'step' => 'code', 'typed' => $to, 'to' => mb_substr( $to, 0, 1 ) . '•••@' . substr( (string) strrchr( $to, '@' ), 1 ), 'left' => 5, 'expires' => time() + 600, 'sent' => time() );
		$respond( 200, array( 'ok' => true, 'check' => $chat_check( $state['chats'][ $token ] ) ) );
	}
	if ( '482913' !== ( $req['code'] ?? null ) || 'code' !== $check['step'] || $check['left'] < 1 ) {
		$left                              = max( 0, (int) ( $check['left'] ?? 0 ) - 1 );
		$state['chats'][ $token ]['check'] = array( 'left' => $left ) + $check;
		$message                           = 0 === $left ? 'Ese código ya no sirve. Pide otro.' : ( 1 === $left ? 'Ese código no es. Te queda un intento.' : 'Ese código no es. Te quedan ' . $left . ' intentos.' );
		$respond( 422, array( 'ok' => false, 'error' => 'wrong_code', 'message' => $message, 'check' => $chat_check( $state['chats'][ $token ] ) ) );
	}
	// Como el hub: sigue con otro token, el de antes ya no abre ese chat, y el agente contesta lo que había preguntado.
	$new                    = 'ct_' . bin2hex( random_bytes( 12 ) );
	$state['chats'][ $new ] = array( 'check' => array( 'step' => 'done', 'to' => $check['to'], 'until' => time() + 86400 ) ) + $state['chats'][ $token ];
	unset( $state['chats'][ $token ] );
	$chat_add( $new, 'agent', $state['chats'][ $new ]['agent']['name'], (string) ( $state['overrides']['chat']['checked_reply'] ?? 'Listo, tu pedido ya va en camino.' ) );
	$respond( 200, array( 'ok' => true, 'chat_token' => $new, 'check' => $chat_check( $state['chats'][ $new ] ) ) );
}

if ( 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/chat/(messages|contact|rating)$#', (string) $path, $m ) ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	header( 'Cache-Control: no-store' );
	$req   = 'POST' === $method ? $public_body() : array();
	$token = 'POST' === $method ? ( $req['chat_token'] ?? null ) : ( $_GET['t'] ?? null );
	if ( null !== $token && ! isset( $state['chats'][ (string) $token ] ) ) {
		$respond( 401, array( 'error' => 'chat_expired' ) );
	}
	if ( 'contact' === $m[2] && 'POST' === $method ) {
		$email = trim( (string) ( $req['email'] ?? '' ) );
		$phone = preg_replace( '/\D/', '', (string) ( $req['phone'] ?? '' ) );
		if ( null === $token ) {
			$respond( 401, array( 'error' => 'chat_expired' ) );
		}
		if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) && strlen( (string) $phone ) < 10 ) {
			$respond( 422, array( 'ok' => false, 'message' => 'Escribe tu WhatsApp o tu correo.', 'errors' => array( 'phone' => array( 'Escribe tu WhatsApp o tu correo.' ) ) ) );
		}
		$state['chats'][ (string) $token ]['contacts'][] = array( 'name' => $req['name'] ?? null, 'email' => '' !== $email, 'phone' => '' !== $phone, 'consents' => $req['consents'] ?? array() );
		$respond( 200, array( 'ok' => true ) );
	}
	if ( 'rating' === $m[2] && 'POST' === $method ) {
		if ( null === $token ) {
			$respond( 401, array( 'ok' => false, 'error' => 'chat_expired' ) );
		}
		$score = $req['score'] ?? null;
		if ( ! is_int( $score ) || $score < 1 || $score > 5 ) {
			$respond( 422, array( 'ok' => false, 'error' => 'invalid_request', 'message' => 'Elige una calificación de 1 a 5.' ) );
		}
		if ( 'closed' !== ( $state['chats'][ (string) $token ]['status'] ?? 'open' ) ) {
			$respond( 409, array( 'ok' => false, 'error' => 'not_closed' ) );
		}
		$state['chats'][ (string) $token ]['rated']    = true;
		$state['chats'][ (string) $token ]['scores'][] = $score;
		$respond( 200, array( 'ok' => true ) );
	}
	if ( 'POST' === $method ) {
		$v5     = (int) ( $req['v'] ?? 0 ) >= 5;
		$text   = trim( (string) ( $req['text'] ?? '' ) );
		$widget = null;
		foreach ( (array) ( $state['overrides']['widgets'] ?? array() ) as $w ) {
			if ( ( $w['id'] ?? '' ) === ( $req['widget_id'] ?? '' ) && 'web_chat' === ( $w['kind'] ?? '' ) ) {
				$widget = $w;
			}
		}
		if ( null === $widget ) {
			$respond( 404, array( 'error' => 'unknown_widget' ) );
		}
		if ( '' === $text || mb_strlen( $text ) > 1000 || 1 !== preg_match( '/^[0-9a-f-]{8,64}$/i', (string) ( $req['client_id'] ?? '' ) ) ) {
			$respond( 422, array( 'error' => 'invalid' ) );
		}
		// Como el hub (0.84.0): si muchas personas comparten la red, una conversación nueva pide un toque.
		if ( null === $token && ! empty( $state['overrides']['chat_verify'] ) && 'persona' !== ( $req['human'] ?? null ) ) {
			header( 'Retry-After: 3600' );
			$respond( 429, array( 'error' => 'rate_limited', 'message' => 'Demasiados intentos. Espera un momento e inténtalo de nuevo.', 'retry_after' => 3600, 'verify' => 'persona' ) );
		}
		if ( null === $token ) {
			$token                     = 'ct_' . bin2hex( random_bytes( 12 ) );
			$state['chats'][ $token ] = array( 'widget_id' => $widget['id'], 'aid' => $req['aid'] ?? null, 'user' => $user_ref( $req['user_token'] ?? null ), 'messages' => array(), 'contacts' => array(), 'pages' => array(), 'agent' => array( 'name' => (string) ( $widget['chat']['agent_name'] ?? 'Sofía' ), 'kind' => 'ai' ) );
		}
		// El mismo client_id devuelve el mismo mensaje.
		foreach ( $state['chats'][ $token ]['messages'] as $old ) {
			if ( ( $old['client_id'] ?? null ) === $req['client_id'] ) {
				$respond( 201, array( 'chat_token' => $token, 'message' => $chat_msg( $old ) + array( 'client_id' => $old['client_id'] ), 'cursor' => $old['id'] ) + ( $v5 ? array( 'check' => $chat_check( $state['chats'][ $token ] ) ) : array() ) );
			}
		}
		$state['chats'][ $token ]['pages'][] = $req['page'] ?? null;
		$state['chats'][ $token ]['status']  = 'open';
		$msg                                 = $chat_add( $token, 'visitor', null, $text, (string) $req['client_id'] );
		$reply                               = array_key_exists( 'reply', (array) ( $state['overrides']['chat'] ?? array() ) ) ? $state['overrides']['chat']['reply'] : '¡Hola! Soy la respuesta de prueba del agente: *te ayudo con eso*.';
		if ( ! empty( $state['overrides']['chat_check'] ) && ! isset( $state['chats'][ $token ]['check'] ) ) {
			$state['chats'][ $token ]['check'] = array( 'step' => 'to' );
			$reply                             = 'Para contarte de tu pedido, comprueba que eres tú en la tarjeta.';
		}
		if ( is_string( $reply ) && 'person' !== $state['chats'][ $token ]['agent']['kind'] ) {
			$chat_add( $token, 'agent', $state['chats'][ $token ]['agent']['name'], $reply );
		}
		$respond( 201, array( 'chat_token' => $token, 'message' => $chat_msg( $msg ) + array( 'client_id' => $msg['client_id'] ), 'cursor' => $msg['id'] ) + ( $v5 ? array( 'check' => $chat_check( $state['chats'][ $token ] ) ) : array() ) );
	}
	if ( 'GET' === $method && 'messages' === $m[2] && null !== $token ) {
		$all   = $state['chats'][ (string) $token ]['messages'];
		$after = (string) ( $_GET['after'] ?? '' );
		$list  = '' === $after ? array_slice( $all, -50 ) : array_slice( array_values( array_filter( $all, static fn( $x ) => strcmp( $x['id'], $after ) > 0 ) ), 0, 50 );
		$last  = end( $all );
		$wait  = is_array( $last ) && 'visitor' === $last['from'];
		if ( '1' === (string) ( $_GET['seen'] ?? '' ) ) {
			$state['chats'][ (string) $token ]['seen'] = $last['id'] ?? null;
		}
		$respond(
			200,
			array(
				'messages' => array_map( $chat_msg, $list ),
				'cursor'   => array() !== $list ? end( $list )['id'] : ( '' !== $after ? $after : null ),
				'typing'   => false,
				'status'   => $state['chats'][ (string) $token ]['status'] ?? 'open',
				'agent'    => $state['chats'][ (string) $token ]['agent'],
				'poll_ms'  => $wait ? 2000 : ( '1' === (string) ( $_GET['seen'] ?? '' ) ? 8000 : 30000 ),
				'rated'    => (bool) ( $state['chats'][ (string) $token ]['rated'] ?? false ),
				'known'    => array() !== ( $state['chats'][ (string) $token ]['contacts'] ?? array() ),
			) + ( (int) ( $_GET['v'] ?? 0 ) >= 5 ? array( 'check' => $chat_check( $state['chats'][ (string) $token ] ) ) : array() )
		);
	}
	$respond( 405, array( 'error' => 'method_not_allowed' ) );
}

if ( 'POST' === $method && 1 === preg_match( '#^/p/(pk_[A-Za-z0-9]+)/(watch|me/redeem|me/share)$#', (string) $path, $m ) ) {
	if ( ! $pk_ok( $m[1] ) ) {
		$respond( 404, array( 'error' => 'unknown_key' ) );
	}
	$req = $public_body();
	if ( 'watch' === $m[2] ) {
		$email = (string) ( $req['email'] ?? '' );
		$phone = (string) ( $req['phone'] ?? '' );
		if ( 1 !== preg_match( '/^\d+$/', (string) ( $req['product_id'] ?? '' ) ) || ! in_array( $req['kind'] ?? '', array( 'back_in_stock', 'price_drop' ), true ) || ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) && strlen( preg_replace( '/\D/', '', $phone ) ) < 7 ) ) {
			$respond( 422, array( 'error' => 'invalid', 'message' => 'Escribe un correo o un WhatsApp válido.', 'errors' => array( 'email' => array( 'Escribe un correo o un WhatsApp válido.' ) ) ) );
		}
		$state['watches'][] = array( 'product_id' => $req['product_id'], 'kind' => $req['kind'], 'channel' => '' !== $email ? 'email' : 'whatsapp', 'consents' => $req['consents'] ?? array(), 'consent_version' => $req['consent_version'] ?? null, 'anonymous_id' => $req['anonymous_id'] ?? null );
		$respond( 200, array( 'ok' => true, 'message' => 'back_in_stock' === $req['kind'] ? 'Te avisaremos cuando vuelva.' : 'Te avisaremos si baja de precio.' ) );
	}
	$ref = $user_ref( isset( $req['token'] ) ? (string) $req['token'] : null );
	if ( null === $ref ) {
		$respond( 401, 'me/share' === $m[2] ? array( 'error' => 'invalid_token' ) : array( 'ok' => false, 'error' => array( 'code' => 'invalid_token' ) ) );
	}
	if ( 'me/share' === $m[2] ) {
		$state['shares'][] = array( 'ref' => $ref, 'channel' => $req['channel'] ?? null );
		$respond( 202, array( 'ok' => true ) );
	}
	$points = array( 'rw_01JF0REWARD000000000001' => 500, 'rw_01JF0REWARD000000000002' => 5000 )[ $req['reward_id'] ?? '' ] ?? null;
	// Como el hub (0.84.0): si ya tiene ese cupón sin usar, es el mismo y no gasta más puntos.
	foreach ( $my_coupons( $ref ) as $mine ) {
		if ( ( $req['reward_id'] ?? '' ) === $mine['reward_id'] ) {
			$balance = 1532 - array_sum( array_map( static fn( $r ) => $r['ref'] === $ref ? (int) $r['points'] : 0, $state['redeems'] ) );
			$respond( 200, array( 'ok' => true, 'balance' => $balance, 'again' => true ) + $redeemed( $mine ) );
		}
	}
	$spent  = array_sum( array_map( static fn( $r ) => $r['ref'] === $ref ? (int) $r['points'] : 0, $state['redeems'] ) );
	if ( null === $points ) {
		$respond( 422, array( 'ok' => false, 'error' => array( 'code' => 'unknown_reward', 'message' => 'Esta recompensa no está disponible.' ) ) );
	}
	if ( 1532 - $spent < $points ) {
		$respond( 422, array( 'ok' => false, 'error' => array( 'code' => 'not_redeemed', 'message' => 'No tienes puntos suficientes.' ) ) );
	}
	$code               = 'PUNTOS-' . strtoupper( bin2hex( random_bytes( 3 ) ) );
	$state['redeems'][] = array( 'ref' => $ref, 'reward_id' => $req['reward_id'], 'points' => $points, 'id' => $cpn_id( $code ), 'code' => $code, 'expires_at' => gmdate( 'Y-m-d', time() + 30 * 86400 ) );
	$mine               = array_values( array_filter( $my_coupons( $ref ), static fn( $c ): bool => $c['id'] === $cpn_id( $code ) ) )[0];
	$respond( 200, array( 'ok' => true, 'balance' => 1532 - $spent - $points, 'again' => false ) + $redeemed( $mine ) );
}

// Saldo a favor (§5.5): firmado; crea el cupón en el sitio con coupon.create antes de responder.
if ( 'POST' === $method && '/v1/s/wallet/redeem' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	$at_home();
	$req     = json_decode( $body, true );
	$balance = (float) ( $state['overrides']['wallet_balance'] ?? '35000.00' );
	if ( ! is_array( $req ) || 1 !== preg_match( '/^wc:\d+$/', (string) ( $req['customer_ref'] ?? '' ) ) ) {
		$respond( 422, array( 'error' => 'invalid' ) );
	}
	if ( $balance <= 0 ) {
		$respond( 409, array( 'ok' => false, 'error' => array( 'code' => 'no_balance' ) ) );
	}
	$amount  = number_format( min( $balance, (float) $req['cart_total'] ), 2, '.', '' );
	$code    = 'SALDO-' . strtoupper( bin2hex( random_bytes( 4 ) ) );
	$nonce   = Hmac::nonce();
	$command = json_encode(
		array(
			'command'    => 'coupon.create',
			'args'       => array( 'code' => $code, 'kind' => 'fixed_cart', 'amount' => $amount, 'expires_at' => gmdate( 'Y-m-d', time() + 86400 ), 'usage_limit' => 1, 'individual_use' => false, 'description' => 'Saldo a favor' ),
			'request_id' => 'wr_' . bin2hex( random_bytes( 8 ) ),
			'nonce'      => $nonce,
			'issued_at'  => gmdate( 'c' ),
		)
	);
	// Como el hub: v2 solo si el plugin dijo que la entiende (0.1.4 o más nuevo) o si la v1 está apagada.
	$commands_url = rtrim( (string) $state['site']['request']['rest_url'], '/' ) . '/commands';
	$speaks_v2    = version_compare( (string) ( $state['site']['request']['plugin_version'] ?? '0' ), '0.1.4', '>=' ) || ! in_array( 1, $signature_versions(), true );
	$header       = $speaks_v2 ? Hmac::header_v2( $state['site']['secret'], 'POST', $commands_url, $command, null, $nonce ) : Hmac::header( $state['site']['secret'], $command );
	$ch           = curl_init( $commands_url );
	curl_setopt_array( $ch, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => $command, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_HTTPHEADER => array( 'Content-Type: application/json', 'X-IGR-Signature: ' . $header ) ) );
	$res    = (string) curl_exec( $ch );
	$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	curl_close( $ch );
	$state['wallet_redeems'][] = array( 'request' => $req, 'coupon_status' => $status, 'code' => $code );
	if ( 200 !== $status ) {
		$respond( 503, array( 'error' => 'coupon_create_failed', 'detail' => substr( $res, 0, 300 ) ) );
	}
	$respond( 200, array( 'coupon' => array( 'code' => $code, 'amount' => $amount, 'expires_at' => gmdate( 'Y-m-d\T23:59:59\Z', time() + 86400 ) ), 'balance' => number_format( $balance, 2, '.', '' ) ) );
}

// La tienda no pudo aplicar el cupón de saldo (0.1.27): el hub lo devuelve en el momento.
if ( 'POST' === $method && '/v1/s/wallet/release' === $path ) {
	if ( ! $verify() ) {
		$respond( 401, array( 'error' => 'signature' ) );
	}
	$at_home();
	$req                        = (array) json_decode( $body, true );
	$state['wallet_releases'][] = $req;
	$respond( isset( $req['code'] ) ? 200 : 202, array( 'ok' => true, 'released' => isset( $req['code'] ) ) );
}

$respond( 404, array( 'error' => 'not_found', 'path' => $path ) );
