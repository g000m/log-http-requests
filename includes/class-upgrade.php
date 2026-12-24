<?php

class LHR_Upgrade
{
    // Table schema version, tracked apart from the plugin version
    const DB_VERSION = 2;

    public $version;
    public $last_version;

    function __construct() {
        $this->version = LHR_VERSION;
        $this->last_version = get_option( 'lhr_version' );

        if ( version_compare( $this->last_version, $this->version, '<' ) ) {
            if ( version_compare( $this->last_version, '0.1.0', '<' ) ) {
                $this->clean_install();
            }
            else {
                $this->run_upgrade();
            }

            update_option( 'lhr_version', $this->version );
        }

        // dbDelta() adds any missing columns to an existing table
        if ( (int) get_option( 'lhr_db_version', 1 ) < self::DB_VERSION ) {
            $this->clean_install();
            update_option( 'lhr_db_version', self::DB_VERSION );
        }
    }


    private function clean_install() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$wpdb->prefix}lhr_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            url TEXT,
            request_args MEDIUMTEXT,
            response MEDIUMTEXT,
            response_headers MEDIUMTEXT,
            runtime VARCHAR(64),
            date_added DATETIME,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
    }


    private function run_upgrade() {
        global $wpdb;
    }
}
