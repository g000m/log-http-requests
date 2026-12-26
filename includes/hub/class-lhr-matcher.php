<?php
/**
 * Pattern matching and in-memory evaluation of the search syntax.
 *
 * The admin search runs in SQL (LHR_Query). Rules and webhook triggers need
 * the same grammar against a single entry in PHP, so they share the parser
 * and this class evaluates the parsed terms.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wildcard patterns and search-term evaluation.
 */
class LHR_Matcher {

	/**
	 * Compiled regexes, keyed by pattern.
	 *
	 * @var string[]
	 */
	private static $regex_cache = array();

	/**
	 * Whether a value matches any pattern (case-insensitive, * is a wildcard).
	 *
	 * @param string          $value    Value to test.
	 * @param string|string[] $patterns One pattern or a list.
	 * @return bool
	 */
	public static function wildcard( $value, $patterns ) {
		$value = strtolower( (string) $value );

		foreach ( (array) $patterns as $pattern ) {
			$pattern = strtolower( (string) $pattern );
			if ( ! isset( self::$regex_cache[ $pattern ] ) ) {
				self::$regex_cache[ $pattern ] = '/^' . str_replace( '\\*', '.*', preg_quote( $pattern, '/' ) ) . '$/s';
			}
			if ( preg_match( self::$regex_cache[ $pattern ], $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parse a search string with the same grammar as the admin search box.
	 *
	 * @param string $search Search string.
	 * @return array[]
	 */
	public static function parse( $search ) {
		return LHR_Store::instance()->query()->parse_search( (string) $search );
	}

	/**
	 * Whether a stored entry (column => value) matches every parsed term.
	 *
	 * @param array[] $terms Parsed terms from parse().
	 * @param array   $entry Entry columns, as written by LHR_Store.
	 * @return bool
	 */
	public static function entry_matches( array $terms, array $entry ) {
		foreach ( $terms as $term ) {
			$hit = self::term_matches( $term, $entry );
			if ( $hit === $term['negate'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Evaluate one term.
	 *
	 * @param array $term  Parsed term.
	 * @param array $entry Entry columns.
	 * @return bool
	 */
	private static function term_matches( array $term, array $entry ) {
		$value = strtolower( (string) $term['value'] );

		switch ( $term['field'] ) {
			case 'status':
				if ( ! ctype_digit( $value ) || empty( $entry['status_code'] ) ) {
					return false;
				}
				return 0 === strpos( (string) (int) $entry['status_code'], $value );

			case 'method':
				return strtolower( (string) ( $entry['method'] ?? '' ) ) === $value;

			case 'source':
			case 'level':
			case 'context':
				return strtolower( (string) ( $entry[ $term['field'] ] ?? '' ) ) === $value;

			case 'host':
				return self::wildcard( $entry['host'] ?? '', $value ) || false !== strpos( strtolower( (string) ( $entry['host'] ?? '' ) ), $value );

			case 'caller':
				return self::contains( $entry['caller'] ?? '', $value );

			case 'rule':
				return in_array( $value, self::csv( $entry['rule_id'] ?? '' ), true );

			case 'action':
				foreach ( self::csv( $entry['rule_action'] ?? '' ) as $action ) {
					if ( $action === $value || 0 === strpos( $action, $value . ':' ) ) {
						return true;
					}
				}
				return false;

			case 'message':
				return self::contains( $entry['message'] ?? '', $value );

			case 'url':
				return self::contains( $entry['url'] ?? '', $value );

			case 'request':
				return self::contains( $entry['request_args'] ?? '', $value );

			case 'response':
				return self::contains( $entry['response'] ?? '', $value );

			case 'header':
				return self::contains( $entry['response_headers'] ?? '', $value );

			default:
				foreach ( array( 'url', 'message', 'request_args', 'response', 'response_headers' ) as $column ) {
					if ( self::contains( $entry[ $column ] ?? '', $value ) ) {
						return true;
					}
				}
				return false;
		}
	}

	/**
	 * Case-insensitive substring test.
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Lowercased needle.
	 * @return bool
	 */
	private static function contains( $haystack, $needle ) {
		return '' !== $needle && false !== strpos( strtolower( (string) $haystack ), $needle );
	}

	/**
	 * Split a comma-separated column into lowercased parts.
	 *
	 * @param string $value Column value.
	 * @return string[]
	 */
	private static function csv( $value ) {
		return array_filter( array_map( 'trim', explode( ',', strtolower( (string) $value ) ) ) );
	}
}
