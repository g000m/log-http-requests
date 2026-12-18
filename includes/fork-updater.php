<?php
/**
 * Fork-only: self-hosted updates from GitHub releases.
 *
 * This file and lib/plugin-update-checker/ exist only in the g000m fork and
 * are never part of an upstream pull request. The "Update URI" plugin header
 * stops WordPress from offering the wordpress.org build over this fork.
 *
 * To ship an update: bump "Version" and LHR_VERSION using a fourth segment
 * (1.5.0.1 -> 1.5.0.2) and push build. .github/workflows/release.yml then tags
 * and publishes the release. Releases marked "pre-release" are ignored.
 */

defined( 'ABSPATH' ) or exit;

if ( ! file_exists( __DIR__ . '/../lib/plugin-update-checker/plugin-update-checker.php' ) ) {
    return;
}

require_once __DIR__ . '/../lib/plugin-update-checker/plugin-update-checker.php';

$GLOBALS['lhr_update_checker'] = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
    'https://github.com/g000m/log-http-requests/',
    dirname( __DIR__ ) . '/log-http-requests.php',
    'log-http-requests'
);

// Install the zip built by .github/workflows/release.yml (clean folder name,
// no dev files). Falls back to GitHub's source zip if a release has none.
$GLOBALS['lhr_update_checker']->getVcsApi()->enableReleaseAssets( '/^log-http-requests\\.zip$/' );

// Only ever update from a published GitHub release. Without this, PUC falls
// back to the newest tag and then to the fork's master branch, which mirrors
// upstream: syncing master to a newer upstream version would make sites
// "update" to stock upstream and lose this fork (including this updater).
add_filter( 'puc_vcs_update_detection_strategies-log-http-requests', function ( $strategies ) {
    return array_intersect_key( $strategies, [ 'latest_release' => true ] );
} );

// Optional, for a private repo or to avoid GitHub API rate limits:
// define( 'LHR_GITHUB_TOKEN', '...' ); in wp-config.php
if ( defined( 'LHR_GITHUB_TOKEN' ) && LHR_GITHUB_TOKEN ) {
    $GLOBALS['lhr_update_checker']->setAuthentication( LHR_GITHUB_TOKEN );
}
