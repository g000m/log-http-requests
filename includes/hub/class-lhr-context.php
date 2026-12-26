<?php
/**
 * Where a request comes from: calling plugin or theme, request context, page.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Caller and context detection.
 */
class LHR_Context {

	/**
	 * Cached context for this PHP request.
	 *
	 * @var string|null
	 */
	private static $context = null;

	/**
	 * Admin, front, cron, rest, ajax or cli.
	 *
	 * @return string
	 */
	public static function context() {
		// REST is only known after parse_request, so don't cache before that.
		if ( null !== self::$context ) {
			return self::$context;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$context = 'cli';
		} elseif ( wp_doing_cron() ) {
			$context = 'cron';
		} elseif ( ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			$context = 'rest';
		} elseif ( wp_doing_ajax() ) {
			$context = 'ajax';
		} elseif ( is_admin() ) {
			$context = 'admin';
		} else {
			$context = 'front';
		}

		if ( did_action( 'parse_request' ) || 'front' !== $context ) {
			self::$context = $context;
		}

		return $context;
	}

	/**
	 * Path of the page that made the request, without the query string
	 * (query strings often carry tokens).
	 *
	 * @return string
	 */
	public static function page() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp-cli';
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- path only, sanitized below.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		return substr( sanitize_text_field( $path ), 0, 255 );
	}

	/**
	 * The plugin, theme or must-use plugin that made the request, from the
	 * call stack: "plugin:slug", "mu-plugin:slug", "theme:slug" or "core".
	 *
	 * @return string
	 */
	public static function caller() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- needed to attribute requests.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 );

		foreach ( $frames as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$caller = self::from_file( $frame['file'] );
			if ( $caller ) {
				return $caller;
			}
		}

		return 'core';
	}

	/**
	 * Map a file path to a component, or '' for core and this plugin.
	 *
	 * @param string $file Absolute file path.
	 * @return string
	 */
	public static function from_file( $file ) {
		$file = wp_normalize_path( $file );

		$own = wp_normalize_path( LHR_DIR ) . '/';
		if ( 0 === strpos( $file, $own ) ) {
			// The fork updater and vendored libraries make their own requests.
			$relative = substr( $file, strlen( $own ) );
			if ( 0 === strpos( $relative, 'lib/' ) || 'includes/fork-updater.php' === $relative ) {
				return 'plugin:' . basename( LHR_DIR );
			}
			return '';
		}

		$roots = array(
			'mu-plugin' => wp_normalize_path( WPMU_PLUGIN_DIR ) . '/',
			'plugin'    => wp_normalize_path( WP_PLUGIN_DIR ) . '/',
			'theme'     => wp_normalize_path( get_theme_root() ) . '/',
		);

		foreach ( $roots as $type => $root ) {
			if ( 0 === strpos( $file, $root ) ) {
				$relative = substr( $file, strlen( $root ) );
				$slug     = strtok( $relative, '/' );
				$slug     = preg_replace( '/\.php$/', '', (string) $slug );
				// The MU loader for this plugin is not a caller.
				if ( 'mu-plugin' === $type && 'lhr-loader' === $slug ) {
					return '';
				}
				return $type . ':' . $slug;
			}
		}

		return '';
	}

	/**
	 * Components with a callback on a hook, for attributing a short-circuit
	 * when more than one filter could have returned it.
	 *
	 * @param string $hook Hook name.
	 * @return string[]
	 */
	public static function hook_callers( $hook ) {
		global $wp_filter;

		$callers = array();
		if ( empty( $wp_filter[ $hook ] ) ) {
			return $callers;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$file = self::callback_file( $callback['function'] );
				if ( ! $file ) {
					continue;
				}
				$caller = self::from_file( $file );
				if ( $caller ) {
					$callers[] = $caller;
				} elseif ( 0 !== strpos( wp_normalize_path( $file ), wp_normalize_path( LHR_DIR ) . '/' ) ) {
					$callers[] = 'core';
				}
			}
		}

		return array_values( array_unique( $callers ) );
	}

	/**
	 * File that defines a callback, or ''.
	 *
	 * @param callable $callback Callback.
	 * @return string
	 */
	private static function callback_file( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) ) {
				$reflection = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( $callback instanceof Closure || is_string( $callback ) ) {
				$reflection = new ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
			return (string) $reflection->getFileName();
		} catch ( ReflectionException $e ) {
			return '';
		}
	}
}
