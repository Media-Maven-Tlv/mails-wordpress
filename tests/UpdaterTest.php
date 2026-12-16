<?php

declare(strict_types=1);

namespace MediaMaven\MailsWp\Tests;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class UpdaterTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('is_wp_error')->alias(fn ($thing) => $thing instanceof \WP_Error);
        Functions\when('wp_remote_retrieve_response_code')->alias(fn ($response) => $response['response']['code'] ?? 0);
        Functions\when('wp_remote_retrieve_body')->alias(fn ($response) => $response['body'] ?? '');
        Functions\when('wp_doing_cron')->justReturn(true);
        Functions\when('wp_parse_url')->alias(fn ($url, $component = -1) => parse_url($url, $component));
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** The GitHub Releases source the updater registers, as the library resolves it. */
    private function githubApi(): object
    {
        $api = new \YahnisElsts\PluginUpdateChecker\v6p0\Vcs\GitHubApi(\Maven_Mails_Updater::REPO_URL);
        $api->enableReleaseAssets('/\.zip($|[?&#])/i', $api::REQUIRE_RELEASE_ASSETS);

        return $api;
    }

    public function test_it_points_at_the_public_release_repository(): void
    {
        $this->assertSame('https://github.com/Media-Maven-Tlv/mails-wordpress/', \Maven_Mails_Updater::REPO_URL);
        $this->assertSame('maven-mails', \Maven_Mails_Updater::SLUG);
    }

    /** @var array<string, list<callable>> filters registered through add_filter() */
    private array $filters = [];

    private function registerUpdater(): object
    {
        // The factory decides plugin-vs-theme by the path living under WP_PLUGIN_DIR.
        if (!defined('WP_PLUGIN_DIR')) {
            define('WP_PLUGIN_DIR', dirname(__DIR__, 2));
        }
        if (!defined('WPMU_PLUGIN_DIR')) {
            define('WPMU_PLUGIN_DIR', sys_get_temp_dir() . '/mu-plugins');
        }
        if (!defined('WP_DEBUG')) {
            define('WP_DEBUG', false);
        }
        foreach (['plugin_basename' => 'maven-mails/maven-mails.php', 'is_admin' => false, 'is_multisite' => false, 'wp_next_scheduled' => false, 'wp_schedule_event' => true] as $function => $value) {
            Functions\when($function)->justReturn($value);
        }
        Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
        Functions\when('trailingslashit')->alias(fn (string $path) => rtrim($path, '/') . '/');
        Functions\when('wp_normalize_path')->returnArg();
        Functions\when('register_deactivation_hook')->justReturn(null);
        // A minimal real filter chain, so the filter our updater registers actually runs.
        $this->filters = [];
        Functions\when('add_filter')->alias(function (string $tag, callable $callback) {
            $this->filters[$tag][] = $callback;

            return true;
        });
        Functions\when('apply_filters')->alias(function (string $tag, $value, ...$args) {
            foreach ($this->filters[$tag] ?? [] as $callback) {
                $value = $callback($value, ...$args);
            }

            return $value;
        });

        return (new \Maven_Mails_Updater(dirname(__DIR__) . '/maven-mails.php'))->register();
    }

    public function test_register_builds_a_github_update_checker_for_the_plugin(): void
    {
        $checker = $this->registerUpdater();

        $this->assertInstanceOf(\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\PluginUpdateChecker::class, $checker);
        $this->assertSame('maven-mails', $checker->slug);
        $this->assertInstanceOf(\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\GitHubApi::class, $checker->getVcsApi());
    }

    public function test_a_release_without_a_zip_asset_never_falls_back_to_a_tag_or_branch_zipball(): void
    {
        $checker = $this->registerUpdater();
        $release = ['tag_name' => 'v0.2.0', 'zipball_url' => 'https://api.github.test/zipball/v0.2.0', 'created_at' => '2026-12-16T00:00:00Z', 'assets' => []];
        $tags = [['name' => 'v0.2.0', 'zipball_url' => 'https://api.github.test/zipball/v0.2.0']];
        Functions\when('wp_remote_get')->alias(fn (string $url) => match (true) {
            str_contains($url, '/releases/latest') => ['response' => ['code' => 200], 'body' => json_encode($release)],
            str_contains($url, '/tags') => ['response' => ['code' => 200], 'body' => json_encode($tags)],
            default => ['response' => ['code' => 200], 'body' => json_encode(['name' => 'master', 'commit' => ['sha' => 'abc', 'commit' => ['committer' => ['date' => '2026-12-16T00:00:00Z']]]])],
        });

        $this->assertNull($checker->getVcsApi()->chooseReference('master'));
    }

    public function test_the_tag_fallback_would_otherwise_resolve_without_the_updater_filter(): void
    {
        // Guards the test above: without our filter the library does pick the tag zipball.
        $api = $this->githubApi();
        $release = ['tag_name' => 'v0.2.0', 'zipball_url' => 'z', 'created_at' => '2026-12-16T00:00:00Z', 'assets' => []];
        $tags = [['name' => 'v0.2.0', 'zipball_url' => 'https://api.github.test/zipball/v0.2.0']];
        Functions\when('wp_remote_get')->alias(fn (string $url) => str_contains($url, '/releases/latest')
            ? ['response' => ['code' => 200], 'body' => json_encode($release)]
            : ['response' => ['code' => 200], 'body' => json_encode($tags)]);

        $this->assertNotNull($api->chooseReference('master'));
    }

    public function test_a_failed_github_request_means_no_update_and_no_exception(): void
    {
        Functions\expect('wp_remote_get')->once()->andReturn(new \WP_Error('http_request_failed', 'cURL error 28: timeout'));
        Actions\expectDone('puc_api_error')->once();

        $this->assertNull($this->githubApi()->getLatestRelease());
    }

    public function test_a_rate_limited_github_response_means_no_update_and_no_exception(): void
    {
        Functions\expect('wp_remote_get')->once()->andReturn([
            'response' => ['code' => 403],
            'body' => '{"message":"API rate limit exceeded"}',
        ]);
        Actions\expectDone('puc_api_error')->once();

        $this->assertNull($this->githubApi()->getLatestRelease());
    }

    public function test_a_release_without_a_zip_asset_is_not_offered(): void
    {
        $release = [
            'tag_name' => 'v0.2.0',
            'zipball_url' => 'https://api.github.test/zipball',
            'created_at' => '2026-12-16T00:00:00Z',
            'assets' => [],
        ];
        Functions\expect('wp_remote_get')->once()->andReturn(['response' => ['code' => 200], 'body' => json_encode($release)]);

        $this->assertNull($this->githubApi()->getLatestRelease());
    }

    public function test_a_release_with_a_zip_asset_is_offered_from_that_asset(): void
    {
        $release = [
            'tag_name' => 'v0.2.0',
            'zipball_url' => 'https://api.github.test/zipball',
            'created_at' => '2026-12-16T00:00:00Z',
            'assets' => [[
                'name' => 'maven-mails-0.2.0.zip',
                'url' => 'https://api.github.test/asset/1',
                'browser_download_url' => 'https://github.test/maven-mails-0.2.0.zip',
                'download_count' => 0,
            ]],
        ];
        Functions\expect('wp_remote_get')->once()->andReturn(['response' => ['code' => 200], 'body' => json_encode($release)]);

        $reference = $this->githubApi()->getLatestRelease();

        $this->assertSame('0.2.0', $reference->version);
        $this->assertSame('https://github.test/maven-mails-0.2.0.zip', $reference->downloadUrl);
    }
}
