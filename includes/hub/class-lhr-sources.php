<?php
/**
 * Ingest sources: named senders with their own token and rate limit.
 *
 * Tokens are shown once when created. Only an HMAC of the token (keyed with
 * the site's auth salt) is stored, in a non-autoloaded option.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Source registry and token checks.
 */
class LHR_Sources {

	const OPTION = 'lhr_sources';

	const TOKEN_PREFIX = 'lhr_';

	/**
	 * All sources, keyed by slug.
	 *
	 * @return array[]
	 */
	public static function all() {
		$sources = get_option( self::OPTION, array() );
		return is_array( $sources ) ? $sources : array();
	}

	/**
	 * Create a source and return its token (only time it is visible).
	 *
	 * @param string $slug       Source slug, stored in the source column.
	 * @param string $label      Display name.
	 * @param int    $rate_limit Events per minute.
	 * @return string|WP_Error Token.
	 */
	public static function create( $slug, $label = '', $rate_limit = 600 ) {
		$slug = sanitize_key( $slug );
		if ( '' === $slug || 'http' === $slug || 'hub' === $slug ) {
			return new WP_Error( 'lhr_source_slug', __( 'Pick a source name other than "http" or "hub".', 'log-http-requests' ) );
		}

		$sources = self::all();
		if ( isset( $sources[ $slug ] ) ) {
			return new WP_Error( 'lhr_source_exists', __( 'A source with that name already exists.', 'log-http-requests' ) );
		}

		$token = self::TOKEN_PREFIX . bin2hex( random_bytes( 20 ) );

		$sources[ $slug ] = array(
			'label'      => $label ? sanitize_text_field( $label ) : $slug,
			'hash'       => self::hash( $token ),
			'hint'       => substr( $token, 0, 8 ) . '…' . substr( $token, -4 ),
			'rate_limit' => max( 1, absint( $rate_limit ) ),
			'enabled'    => true,
			'created'    => time(),
			'last_seen'  => 0,
		);
		update_option( self::OPTION, $sources, false );

		return $token;
	}

	/**
	 * Remove a source. Its token stops working at once.
	 *
	 * @param string $slug Slug.
	 * @return bool
	 */
	public static function revoke( $slug ) {
		$sources = self::all();
		if ( ! isset( $sources[ $slug ] ) ) {
			return false;
		}
		unset( $sources[ $slug ] );
		update_option( self::OPTION, $sources, false );
		return true;
	}

	/**
	 * Slug of the source a token belongs to, or ''.
	 *
	 * @param string $token Token from the request.
	 * @return string
	 */
	public static function authenticate( $token ) {
		$token = trim( (string) $token );
		if ( 0 !== strpos( $token, self::TOKEN_PREFIX ) || strlen( $token ) > 128 ) {
			return '';
		}

		$hash = self::hash( $token );
		foreach ( self::all() as $slug => $source ) {
			if ( ! empty( $source['enabled'] ) && hash_equals( (string) $source['hash'], $hash ) ) {
				return (string) $slug;
			}
		}

		return '';
	}

	/**
	 * Count events against the source's per-minute limit.
	 *
	 * Fixed one-minute window in the object cache or a transient. Good enough
	 * for a single server; a Cloudflare Worker in front of this endpoint is
	 * the place for strict, distributed limits.
	 *
	 * @param string $slug  Slug.
	 * @param int    $count Events in this call.
	 * @return true|WP_Error
	 */
	public static function take( $slug, $count ) {
		$sources = self::all();
		$limit   = isset( $sources[ $slug ]['rate_limit'] ) ? (int) $sources[ $slug ]['rate_limit'] : 600;
		$key     = 'lhr_rl_' . md5( $slug . '|' . gmdate( 'YmdHi' ) );

		$used = (int) get_transient( $key );
		if ( $used + $count > $limit ) {
			return new WP_Error(
				'lhr_rate_limited',
				__( 'Rate limit reached for this source.', 'log-http-requests' ),
				array(
					'status'      => 429,
					'retry_after' => 60 - (int) gmdate( 's' ),
				)
			);
		}
		set_transient( $key, $used + $count, 2 * MINUTE_IN_SECONDS );

		// Record last use at most once a minute to avoid option writes per event.
		// Users ingesting with an application password have no source entry.
		if ( isset( $sources[ $slug ] ) && ( empty( $sources[ $slug ]['last_seen'] ) || time() - (int) $sources[ $slug ]['last_seen'] > 60 ) ) {
			$sources[ $slug ]['last_seen'] = time();
			update_option( self::OPTION, $sources, false );
		}

		return true;
	}

	/**
	 * Keyed hash of a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private static function hash( $token ) {
		return hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
	}
}
