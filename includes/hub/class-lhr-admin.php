<?php
/**
 * Admin: Rules and Hub tabs on Tools > Log HTTP Requests.
 *
 * Prototype note: rules, forwarders and webhooks are edited as JSON with
 * validation. Proper forms come later; the stored shapes stay the same.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin tabs and form handlers.
 */
class LHR_Admin {

	/**
	 * Placeholder shown instead of stored secrets; saving it keeps the old value.
	 */
	const KEEP = '__keep__';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_lhr_save_rules', array( $this, 'save_rules' ) );
		add_action( 'admin_post_lhr_save_hub', array( $this, 'save_hub' ) );
		add_action( 'admin_post_lhr_source', array( $this, 'source' ) );
		add_action( 'admin_post_lhr_hub_run', array( $this, 'run' ) );
	}

	/**
	 * Tab slugs and labels.
	 *
	 * @return string[]
	 */
	public static function tabs() {
		return array(
			'log'   => __( 'Log', 'log-http-requests' ),
			'rules' => __( 'Rules', 'log-http-requests' ),
			'hub'   => __( 'Hub', 'log-http-requests' ),
		);
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	public static function current() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'log'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		return isset( self::tabs()[ $tab ] ) ? $tab : 'log';
	}

	/**
	 * Tab URL.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab ) {
		return admin_url( 'tools.php?page=log-http-requests' . ( 'log' === $tab ? '' : '&tab=' . $tab ) );
	}

	/**
	 * Print the tab bar and any notice.
	 */
	public static function nav() {
		$current = self::current();
		echo '<nav class="nav-tab-wrapper lhr-tabs">';
		foreach ( self::tabs() as $tab => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( $tab ) ),
				$tab === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		$notice = get_transient( 'lhr_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'lhr_notice_' . get_current_user_id() );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $notice['type'] ),
				wp_kses( $notice['text'], array( 'code' => array() ) )
			);
		}
	}

	/**
	 * Render a non-log tab.
	 *
	 * @param string $tab Tab.
	 */
	public static function render( $tab ) {
		include LHR_DIR . '/templates/page-' . ( 'rules' === $tab ? 'rules' : 'hub' ) . '.php';
	}

	/**
	 * Check capability and nonce for a form.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'log-http-requests' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Remember a notice for the next page view and go back to a tab.
	 *
	 * @param string $tab  Tab.
	 * @param string $type success, error, warning.
	 * @param string $text Message (code tags allowed).
	 */
	private function back( $tab, $type, $text ) {
		set_transient(
			'lhr_notice_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * Decode a JSON list from a textarea.
	 *
	 * @param string $field POST field.
	 * @return array|WP_Error
	 */
	private function json_list( $field ) {
		$raw = isset( $_POST[ $field ] ) ? trim( (string) wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); JSON is validated field by field.
		if ( '' === $raw ) {
			return array();
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ! wp_is_numeric_array( $data ) ) {
			return new WP_Error( 'lhr_json', __( 'Enter a JSON list: [ {...}, {...} ].', 'log-http-requests' ) . ' ' . json_last_error_msg() );
		}
		return $data;
	}

	/**
	 * Save rules and the dry-run switch.
	 */
	public function save_rules() {
		$this->guard( 'lhr_save_rules' );

		$rules = $this->json_list( 'rules' );
		if ( is_wp_error( $rules ) ) {
			$this->back( 'rules', 'error', esc_html( $rules->get_error_message() ) );
		}

		$clean = array();
		$ids   = array();
		foreach ( $rules as $rule ) {
			$valid = LHR_Rules::validate( (array) $rule );
			if ( is_wp_error( $valid ) ) {
				$this->back( 'rules', 'error', esc_html( $valid->get_error_message() ) );
			}
			if ( isset( $ids[ $valid['id'] ] ) ) {
				/* translators: %s: rule id */
				$this->back( 'rules', 'error', esc_html( sprintf( __( 'Two rules use the id "%s".', 'log-http-requests' ), $valid['id'] ) ) );
			}
			$ids[ $valid['id'] ] = true;
			unset( $valid['origin'] );
			$clean[] = $valid;
		}

		update_option( 'lhr_rules', $clean, false );
		update_option( 'lhr_rules_dry_run', ! empty( $_POST['dry_run'] ), false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		/* translators: %d: number of rules */
		$this->back( 'rules', 'success', esc_html( sprintf( _n( '%d rule saved.', '%d rules saved.', count( $clean ), 'log-http-requests' ), count( $clean ) ) ) );
	}

	/**
	 * Save forwarders or webhooks.
	 */
	public function save_hub() {
		$this->guard( 'lhr_save_hub' );

		$which = isset( $_POST['which'] ) && 'webhooks' === $_POST['which'] ? 'webhooks' : 'forwarders'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$list  = $this->json_list( $which );
		if ( is_wp_error( $list ) ) {
			$this->back( 'hub', 'error', esc_html( $list->get_error_message() ) );
		}

		$option   = 'webhooks' === $which ? LHR_Webhooks::OPTION : LHR_Forwarders::OPTION;
		$existing = array();
		foreach ( (array) get_option( $option, array() ) as $item ) {
			$existing[ $item['id'] ?? '' ] = $item;
		}

		$clean = array();
		foreach ( $list as $item ) {
			$item = (array) $item;
			$id   = sanitize_key( $item['id'] ?? '' );
			foreach ( array( 'token', 'secret' ) as $secret ) {
				if ( isset( $item[ $secret ] ) && self::KEEP === $item[ $secret ] ) {
					$item[ $secret ] = $existing[ $id ][ $secret ] ?? '';
				}
			}
			$valid = 'webhooks' === $which ? LHR_Webhooks::validate( $item ) : LHR_Forwarders::validate( $item );
			if ( is_wp_error( $valid ) ) {
				$this->back( 'hub', 'error', esc_html( $valid->get_error_message() ) );
			}
			$clean[] = $valid;
		}

		update_option( $option, $clean, false );
		LHR_Hub::instance()->schedule();

		/* translators: 1: count, 2: forwarders or webhooks */
		$this->back( 'hub', 'success', esc_html( sprintf( __( 'Saved %1$d %2$s.', 'log-http-requests' ), count( $clean ), $which ) ) );
	}

	/**
	 * Create or revoke an ingest source.
	 */
	public function source() {
		$this->guard( 'lhr_source' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';

		if ( ! empty( $_POST['revoke'] ) ) {
			LHR_Sources::revoke( $slug );
			/* translators: %s: source name */
			$this->back( 'hub', 'success', esc_html( sprintf( __( 'Source "%s" revoked. Its token no longer works.', 'log-http-requests' ), $slug ) ) );
		}

		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$rate  = isset( $_POST['rate'] ) ? absint( $_POST['rate'] ) : 600;
		// phpcs:enable

		$token = LHR_Sources::create( $slug, $label, $rate );
		if ( is_wp_error( $token ) ) {
			$this->back( 'hub', 'error', esc_html( $token->get_error_message() ) );
		}

		/* translators: 1: source name, 2: token */
		$this->back( 'hub', 'success', sprintf( esc_html__( 'Source "%1$s" created. Copy its token now, it is not shown again: %2$s', 'log-http-requests' ), esc_html( $slug ), '<code>' . esc_html( $token ) . '</code>' ) );
	}

	/**
	 * Run the worker now.
	 */
	public function run() {
		$this->guard( 'lhr_hub_run' );
		$result = LHR_Hub::instance()->tick();
		$text   = false === $result ? __( 'Another worker run is in progress.', 'log-http-requests' ) : __( 'Worker ran: ', 'log-http-requests' ) . wp_json_encode( $result );
		$this->back( 'hub', 'success', esc_html( $text ) );
	}

	/**
	 * Pretty JSON for a textarea, with secrets replaced by the keep marker.
	 *
	 * @param array $items Stored list.
	 * @return string
	 */
	public static function masked_json( array $items ) {
		foreach ( $items as &$item ) {
			foreach ( array( 'token', 'secret' ) as $secret ) {
				if ( ! empty( $item[ $secret ] ) ) {
					$item[ $secret ] = self::KEEP;
				}
			}
		}
		unset( $item );
		return $items ? (string) wp_json_encode( $items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) : '';
	}
}
