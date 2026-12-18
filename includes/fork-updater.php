<?php
/**
 * Fork-only: self-hosted updates from GitHub releases.
 *
 * This file and lib/plugin-update-checker/ exist only in the g000m fork and
 * are never part of an upstream pull request. The "Update URI" plugin header
 * stops WordPress from offering the wordpress.org build over this fork.
 *
 * Update checks read plugin-info.json, which .github/workflows/release.yml
 * attaches to every release. The /releases/latest/download/ URL is a plain
 * file download, not the GitHub REST API, so checks make one request and are
 * not subject to the API's 60-requests-per-hour anonymous limit. It only
 * resolves to published, non-pre-release releases, so sites can never be
 * "updated" to the master branch (which mirrors upstream).
 *
 * To ship an update: bump "Version" and LHR_VERSION using a fourth segment
 * (1.5.0.4 -> 1.5.0.5) and push build. The workflow tags and publishes it.
 */

defined( 'ABSPATH' ) or exit;

if ( ! file_exists( __DIR__ . '/../lib/plugin-update-checker/plugin-update-checker.php' ) ) {
    return;
}

require_once __DIR__ . '/../lib/plugin-update-checker/plugin-update-checker.php';

$GLOBALS['lhr_update_checker'] = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
    'https://github.com/g000m/log-http-requests/releases/latest/download/plugin-info.json',
    dirname( __DIR__ ) . '/log-http-requests.php',
    'log-http-requests'
);
