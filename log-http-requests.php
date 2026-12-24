<?php
/*
Plugin Name: Log HTTP Requests
Description: Log all those pesky WP HTTP requests
Version: 1.5.0.5
Author: FacetWP, LLC
Author URI: https://facetwp.com/
Text Domain: log-http-requests
Domain Path: /languages
Update URI: https://github.com/g000m/log-http-requests

Copyright 2023 FacetWP, LLC

This program is free software; you can redistribute it and/or
modify it under the terms of the GNU General Public License
as published by the Free Software Foundation; either version 2
of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, see <http://www.gnu.org/licenses/>.
*/

defined( 'ABSPATH' ) or exit;

// Fork-only: updates from GitHub releases (see includes/fork-updater.php)
require_once __DIR__ . '/includes/fork-updater.php';

class Log_HTTP_Requests
{
    public $query;
    public $start_time;
    public static $instance;


    function __construct() {

        // setup variables
        define( 'LHR_VERSION', '1.5.0.5' );
        define( 'LHR_DIR', dirname( __FILE__ ) );
        define( 'LHR_URL', plugins_url( '', __FILE__ ) );
        define( 'LHR_BASENAME', plugin_basename( __FILE__ ) );

        add_action( 'init', [ $this, 'init' ] );
        add_action( 'admin_menu', [ $this, 'admin_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'admin_scripts' ] );
        add_filter( 'http_request_args', [ $this, 'start_timer' ] );
        add_action( 'http_api_debug', [ $this, 'capture_request' ], 10, 5 );
        add_action( 'lhr_cleanup_cron', [ $this, 'cleanup' ] );
        add_action( 'wp_ajax_lhr_query', [ $this, 'lhr_query' ] );
        add_action( 'wp_ajax_lhr_clear', [ $this, 'lhr_clear' ] );
        add_action( 'admin_post_lhr_log_all_headers', [ $this, 'toggle_log_all_headers' ] );
    }


    public static function instance() {
        if ( ! isset( self::$instance ) ) {
            self::$instance = new self;
        }
        return self::$instance;
    }


    function init() {
        include( LHR_DIR . '/includes/class-upgrade.php' );
        include( LHR_DIR . '/includes/class-query.php' );

        new LHR_Upgrade();
        $this->query = new LHR_Query();

        if ( ! wp_next_scheduled( 'lhr_cleanup_cron' ) ) {
            wp_schedule_single_event( time() + 86400, 'lhr_cleanup_cron' );
        }
    }


    function cleanup() {
        global $wpdb;

        $expires = apply_filters( 'lhr_expiration_days', 1 );
        $expires_date = gmdate( 'Y-m-d H:i:s', strtotime( '-' . absint( $expires ) . ' days' ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}lhr_log WHERE date_added < %s", $expires_date ) );
    }


    function admin_menu() {
        $hook = add_management_page( 'Log HTTP Requests', 'Log HTTP Requests', 'manage_options', 'log-http-requests', [ $this, 'settings_page' ] );
        add_action( 'load-' . $hook, [ $this, 'load_settings_page' ] );
    }


    function load_settings_page() {
        add_filter( 'screen_settings', [ $this, 'screen_settings' ] );
    }


    /**
     * Screen Options panel. These preferences are stored in the browser and
     * applied by admin.js (any input with data-lhr-pref); nothing is saved
     * on the server.
     */
    function screen_settings( $settings ) {
        ob_start();
        ?>
        <fieldset class="screen-options lhr-screen-options">
            <legend><?php echo esc_html__( 'Pagination', 'log-http-requests' ); ?></legend>
            <label for="lhr-per-page"><?php echo esc_html__( 'Number of requests per page:', 'log-http-requests' ); ?></label>
            <input type="number" id="lhr-per-page" class="screen-per-page" step="1" min="1" max="500" maxlength="3" value="50" data-default="50" data-lhr-pref="perPage">
        </fieldset>
        <fieldset class="metabox-prefs lhr-screen-options">
            <legend><?php echo esc_html__( 'Dates', 'log-http-requests' ); ?></legend>
            <label for="lhr-exact-dates">
                <input type="checkbox" id="lhr-exact-dates" data-lhr-pref="exactDates">
                <?php echo esc_html__( 'Show exact dates instead of relative times', 'log-http-requests' ); ?>
            </label>
        </fieldset>
        <?php
        return $settings . ob_get_clean();
    }


    function settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'log-http-requests' ) );
        }
        include( LHR_DIR . '/templates/page-settings.php' );
    }


    function admin_scripts( $hook ) {
        if ( 'tools_page_log-http-requests' == $hook ) {
            wp_enqueue_script( 'lhr', LHR_URL . '/assets/js/admin.js', [ 'jquery' ], LHR_VERSION );
            wp_enqueue_style( 'lhr', LHR_URL . '/assets/css/admin.css', [], LHR_VERSION );
            wp_enqueue_style( 'media-views' );
        }
    }


    function validate() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die();
        }

        check_ajax_referer( 'lhr_nonce' );
    }


    function lhr_query() {
        $this->validate();

        $data = isset( $_POST['data'] ) && is_array( $_POST['data'] ) ? $_POST['data'] : [];
        $output = [
            'rows'  => LHR()->query->get_results( $data ),
            'pager' => LHR()->query->paginate(),
            // Already counted by the listing query (FOUND_ROWS), no extra query
            'total'    => (int) LHR()->query->pager_args['total_rows'],
            'page'     => (int) LHR()->query->pager_args['page'],
            'per_page' => (int) LHR()->query->pager_args['per_page'],
        ];

        wp_send_json( $output );
    }


    function lhr_clear() {
        $this->validate();

        LHR()->query->truncate_table();
    }


    function start_timer( $args ) {
        $this->start_time = microtime( true );
        return $args;
    }


    function capture_request( $response, $context, $transport, $args, $url ) {
        global $wpdb;

        if ( false !== strpos( $url, 'doing_wp_cron' ) ) {
            return;
        }

        $args = $this->redact_request( $args );
        $response = $this->filter_response_headers( $response, $url );
        $response = $this->redact_response( $response );

        // Response headers get their own column so they can be shown and searched
        $response_headers = null;
        if ( is_array( $response ) && isset( $response['headers'] ) ) {
            $response_headers = empty( $response['headers'] ) ? null : wp_json_encode( $response['headers'] );
            unset( $response['headers'] );
        }

        // False to ignore current row
        $log_data = apply_filters( 'lhr_log_data', [
            'url' => esc_url_raw( $url ),
            'request_args' => wp_json_encode( $args ),
            'response' => wp_json_encode( $response ),
            'response_headers' => $response_headers,
            'runtime' => floatval( microtime( true ) - $this->start_time ),
            'date_added' => gmdate( 'Y-m-d H:i:s' )
        ]);

        if ( false !== $log_data ) {
            $wpdb->insert( 
                $wpdb->prefix . 'lhr_log', 
                $log_data,
                [ '%s', '%s', '%s', '%s', '%f', '%s' ]
            );
        }
    }


    /**
     * Response headers to keep, by host. Keys are hostnames (* wildcards
     * allowed, "*" alone matches every host), values are lists of header
     * names (* wildcards allowed). Rate-limit headers are kept by default.
     */
    function logged_headers( $url ) {
        $headers = [
            '*' => [ 'x-rate-limit-*', 'x-ratelimit-*', 'ratelimit-*', 'retry-after' ],
        ];

        return (array) apply_filters( 'lhr_log_headers', $headers, $url );
    }


    /**
     * Timestamp until which every response header is logged, or 0.
     */
    function log_all_headers_until() {
        $until = (int) get_option( 'lhr_log_all_headers_until', 0 );
        return ( $until > time() ) ? $until : 0;
    }


    /**
     * How long "log all headers" stays on, in seconds.
     */
    function log_all_headers_duration() {
        return max( 60, absint( apply_filters( 'lhr_log_all_headers_duration', DAY_IN_SECONDS ) ) );
    }


    /**
     * Turn "log all headers" on for a limited time, or off (admin-post).
     */
    function toggle_log_all_headers() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'log-http-requests' ) );
        }

        check_admin_referer( 'lhr_log_all_headers' );

        if ( ! empty( $_POST['enable'] ) ) {
            update_option( 'lhr_log_all_headers_until', time() + $this->log_all_headers_duration(), false );
        }
        else {
            delete_option( 'lhr_log_all_headers_until' );
        }

        wp_safe_redirect( admin_url( 'tools.php?page=log-http-requests' ) );
        exit;
    }


    /**
     * The response headers object doesn't survive JSON encoding (it is
     * stored as {}), so convert it to an array and keep only the headers
     * worth logging: all of them on errors or while "log all headers" is
     * on, otherwise the ones listed for this host.
     */
    function filter_response_headers( $response, $url ) {
        if ( ! is_array( $response ) || ! isset( $response['headers'] ) ) {
            return $response;
        }

        $headers = $response['headers'];
        if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
            $headers = $headers->getAll();
        }
        elseif ( $headers instanceof Traversable ) {
            $headers = iterator_to_array( $headers );
        }
        $headers = is_array( $headers ) ? $headers : [];

        $code = isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
        $log_all = $this->log_all_headers_until() || ( 400 <= $code && apply_filters( 'lhr_log_all_headers_on_error', true, $code, $url ) );

        if ( ! $log_all ) {
            $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
            $patterns = [];

            foreach ( $this->logged_headers( $url ) as $host_pattern => $names ) {
                if ( $this->matches_pattern( $host, [ $host_pattern ] ) ) {
                    $patterns = array_merge( $patterns, (array) $names );
                }
            }

            foreach ( $headers as $name => $value ) {
                if ( ! $this->matches_pattern( $name, $patterns ) ) {
                    unset( $headers[ $name ] );
                }
            }
        }

        $response['headers'] = $headers;

        return $response;
    }


    /**
     * Header names (case-insensitive, * wildcards allowed) whose values are
     * replaced before they are logged. "cookie" and "set-cookie" also cover
     * the request and response cookie lists.
     */
    function redacted_headers() {
        $headers = [
            'authorization',
            'proxy-authorization',
            'cookie',
            'set-cookie',
            'x-api-key',
            'api-key',
            'api-appid',
            'x-auth-token',
            'x-access-token',
            'x-csrf-token',
            'x-wp-nonce',
        ];

        return array_map( 'strtolower', (array) apply_filters( 'lhr_redact_headers', $headers ) );
    }


    /**
     * Whether a header name or hostname matches any of the patterns
     * (case-insensitive, * is a wildcard).
     */
    function matches_pattern( $name, $patterns ) {
        $name = strtolower( (string) $name );

        foreach ( $patterns as $pattern ) {
            $regex = '/^' . str_replace( '\\*', '.*', preg_quote( strtolower( (string) $pattern ), '/' ) ) . '$/';
            if ( preg_match( $regex, $name ) ) {
                return true;
            }
        }

        return false;
    }


    /**
     * Replace the values of secret headers (API keys, auth, cookies).
     */
    function redact_headers( $headers, $redacted ) {
        if ( ! is_array( $headers ) ) {
            return $headers;
        }

        foreach ( $headers as $name => $value ) {
            if ( $this->matches_pattern( $name, $redacted ) ) {
                $headers[ $name ] = '[redacted]';
            }
        }

        return $headers;
    }


    /**
     * Replace cookie values. Cookies are WP_Http_Cookie objects or
     * name => value pairs; objects are cloned so the live request and
     * response are not changed.
     */
    function redact_cookies( $cookies ) {
        if ( ! is_array( $cookies ) ) {
            return $cookies;
        }

        foreach ( $cookies as $key => $cookie ) {
            if ( is_object( $cookie ) ) {
                $cookie = clone $cookie;
                $cookie->value = '[redacted]';
            }
            else {
                $cookie = '[redacted]';
            }
            $cookies[ $key ] = $cookie;
        }

        return $cookies;
    }


    function redact_request( $args ) {
        if ( ! is_array( $args ) ) {
            return $args;
        }

        $redacted = $this->redacted_headers();

        if ( isset( $args['headers'] ) ) {
            $args['headers'] = $this->redact_headers( $args['headers'], $redacted );
        }

        if ( ! empty( $args['cookies'] ) && $this->matches_pattern( 'cookie', $redacted ) ) {
            $args['cookies'] = $this->redact_cookies( $args['cookies'] );
        }

        return $args;
    }


    function redact_response( $response ) {
        if ( ! is_array( $response ) ) {
            return $response;
        }

        $redacted = $this->redacted_headers();

        if ( isset( $response['headers'] ) ) {
            $response['headers'] = $this->redact_headers( $response['headers'], $redacted );
        }

        if ( ! empty( $response['cookies'] ) && $this->matches_pattern( 'set-cookie', $redacted ) ) {
            $response['cookies'] = $this->redact_cookies( $response['cookies'] );
        }

        return $response;
    }
}


function LHR() {
    return Log_HTTP_Requests::instance();
}


LHR();
