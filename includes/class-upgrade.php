<?php

class LHR_Upgrade
{
    // Table schema version, tracked apart from the plugin version
    const DB_VERSION = 3;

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
            source VARCHAR(64) DEFAULT 'http',
            level VARCHAR(16) DEFAULT 'info',
            method VARCHAR(10),
            status_code SMALLINT UNSIGNED,
            host VARCHAR(191),
            caller VARCHAR(191),
            context VARCHAR(16),
            page VARCHAR(255),
            rule_id VARCHAR(191),
            rule_action VARCHAR(191),
            message TEXT,
            meta MEDIUMTEXT,
            PRIMARY KEY  (id),
            KEY date_added (date_added),
            KEY source (source),
            KEY status_code (status_code),
            KEY host (host)
        ) $charset_collate;";

        // Hub: queued webhook deliveries
        $sql_outbox = "CREATE TABLE {$wpdb->prefix}lhr_outbox (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind VARCHAR(32) NOT NULL,
            target VARCHAR(64) NOT NULL,
            payload MEDIUMTEXT,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt DATETIME,
            last_error TEXT,
            date_added DATETIME,
            PRIMARY KEY  (id),
            KEY status_next (status, next_attempt)
        ) $charset_collate;";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
        dbDelta( $sql_outbox );
    }


    private function run_upgrade() {
        global $wpdb;
    }
}
