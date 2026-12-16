<?php

declare(strict_types=1);

use YahnisElsts\PluginUpdateChecker\v6\PucFactory;

/**
 * Auto-updates from the GitHub Releases of Media-Maven-Tlv/mails-wordpress.
 *
 * Update checks run unattended in the background, so a failed or rate-limited
 * GitHub request must look like "no update available": plugin-update-checker
 * returns no update in that case and only fires its `puc_api_error` action.
 */
final class Maven_Mails_Updater
{
    public const REPO_URL = 'https://github.com/Media-Maven-Tlv/mails-wordpress/';
    public const SLUG = 'maven-mails';

    public function __construct(private readonly string $pluginFile) {}

    public function register(): object
    {
        $checker = PucFactory::buildUpdateChecker(self::REPO_URL, $this->pluginFile, self::SLUG);

        // The release zip built by build.sh carries vendor/; GitHub's auto-generated
        // source zipball does not, so never fall back to it.
        $api = $checker->getVcsApi();
        $api->enableReleaseAssets('/\.zip($|[?&#])/i', $api::REQUIRE_RELEASE_ASSETS);

        // Releases only. By default PUC falls back to the highest tag and then the branch,
        // both of which are served as GitHub's vendor-less source zipball, so a release whose
        // zip asset is missing (e.g. a CI upload that failed) would install a broken plugin.
        add_filter(
            $checker->getUniqueName('vcs_update_detection_strategies'),
            static fn (array $strategies): array => array_intersect_key($strategies, [$api::STRATEGY_LATEST_RELEASE => true]),
        );

        return $checker;
    }
}
