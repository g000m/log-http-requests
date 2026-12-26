<?php
/**
 * Registers the MCP tools as WordPress Abilities (WP 6.9+), so they show in
 * /wp-json/wp-abilities/v1 and in the official MCP Adapter.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Abilities API bridge.
 */
class LHR_Abilities {

	/**
	 * Register hooks if the Abilities API exists.
	 */
	public function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'abilities' ) );
	}

	/**
	 * Register the category.
	 */
	public function category() {
		wp_register_ability_category(
			'lhr-logs',
			array(
				'label'       => __( 'HTTP request logs', 'log-http-requests' ),
				'description' => __( 'Read the outgoing HTTP request log and ingested events.', 'log-http-requests' ),
			)
		);
	}

	/**
	 * Register one ability per MCP tool.
	 */
	public function abilities() {
		foreach ( LHR_MCP::tools() as $name => $tool ) {
			$callback = $tool['callback'];
			wp_register_ability(
				'lhr/' . str_replace( '_', '-', $name ),
				array(
					'label'               => $tool['title'],
					'description'         => $tool['description'],
					'category'            => 'lhr-logs',
					'input_schema'        => $tool['schema'],
					'execute_callback'    => function ( $input = array() ) use ( $callback ) {
						return call_user_func( $callback, is_array( $input ) ? $input : array() );
					},
					'permission_callback' => function () {
						return current_user_can( LHR_REST::read_capability() );
					},
					'meta'                => array(
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
						'show_in_rest' => true,
					),
				)
			);
		}
	}
}
