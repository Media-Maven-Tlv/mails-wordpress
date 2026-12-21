<?php

declare(strict_types=1);

namespace MediaMaven\MailsWp\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use MediaMaven\Mails\MailsClient;
use MediaMaven\Mails\NativeCurlExecutor;

final class SettingsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const STORED = ['api_url' => 'https://old.test', 'api_key' => 'old_key_secret', 'from' => 'old@old.test'];

    /** @var array<string, mixed> */
    private array $options = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->options = ['maven_mails_settings' => self::STORED];
        Functions\when('get_option')->alias(fn (string $name, $default = false) => $this->options[$name] ?? $default);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $senders key, address (display_name and domain are filled in) */
    private function sendersExecutor(array $senders): ScriptedExecutor
    {
        $wire = array_map(fn (array $row) => $row + ['display_name' => 'Shop', 'reply_to' => null, 'domain' => substr((string) strrchr($row['address'], '@'), 1)], $senders);

        return new ScriptedExecutor([ScriptedExecutor::json(['data' => $wire])]);
    }

    private function settings(ScriptedExecutor $executor): \Maven_Mails_Settings
    {
        return new \Maven_Mails_Settings(
            fn (string $url, string $key, ?string $from) => new MailsClient($url, $key, $from, $executor),
        );
    }

    private function input(array $override = []): array
    {
        return $override + ['api_url' => 'https://mails.test', 'api_key' => 'new_key', 'from' => 'Shop <shop@example.com>'];
    }

    public function test_the_default_client_uses_the_plugins_tighter_http_timeouts_not_the_library_defaults(): void
    {
        $client = (new \Maven_Mails_Settings())->client();

        $this->assertInstanceOf(MailsClient::class, $client);
        $executor = (new \ReflectionProperty(MailsClient::class, 'executor'))->getValue($client);
        $this->assertInstanceOf(NativeCurlExecutor::class, $executor);
        $connect = (new \ReflectionProperty(NativeCurlExecutor::class, 'connectTimeoutSeconds'))->getValue($executor);
        $total = (new \ReflectionProperty(NativeCurlExecutor::class, 'timeoutSeconds'))->getValue($executor);
        $this->assertSame(\Maven_Mails_Settings::HTTP_CONNECT_TIMEOUT_SECONDS, $connect);
        $this->assertSame(\Maven_Mails_Settings::HTTP_TIMEOUT_SECONDS, $total);
        $this->assertLessThan(10, $connect);
        $this->assertLessThan(30, $total);
    }

    public function test_a_from_address_that_is_a_sender_profile_is_saved(): void
    {
        $executor = $this->sendersExecutor([['key' => 'other', 'address' => 'other@example.com'], ['key' => 'shop', 'address' => 'shop@example.com']]);
        $saved = null;
        Functions\expect('update_option')->once()->andReturnUsing(function (string $name, $value) use (&$saved) {
            $saved = [$name, $value];

            return true;
        });

        $result = $this->settings($executor)->save($this->input(['from' => 'Shop <shop@example.com>']));

        $this->assertTrue($result['saved']);
        $this->assertNull($result['error']);
        $this->assertSame(['maven_mails_settings', ['api_url' => 'https://mails.test', 'api_key' => 'new_key', 'from' => 'Shop <shop@example.com>']], $saved);
        $this->assertSame('GET', $executor->requests[0]['method']);
        $this->assertSame('https://mails.test/v1/senders', $executor->requests[0]['url']);
        $this->assertSame('Bearer new_key', $executor->requests[0]['headers']['authorization'], 'checked with the submitted credentials');
    }

    public function test_address_matching_ignores_case_and_a_plain_address_works(): void
    {
        Functions\expect('update_option')->once()->andReturn(true);

        $result = $this->settings($this->sendersExecutor([['key' => 'shop', 'address' => 'shop@example.com']]))
            ->save($this->input(['from' => 'SHOP@Example.COM']));

        $this->assertTrue($result['saved']);
    }

    public function test_an_address_that_is_not_a_profile_is_rejected_and_update_option_is_never_called(): void
    {
        Functions\expect('update_option')->never();
        Functions\expect('add_option')->never();

        $result = $this->settings($this->sendersExecutor([['key' => 'other', 'address' => 'other@example.com']]))
            ->save($this->input(['from' => 'Shop <shop@example.com>']));

        $this->assertFalse($result['saved']);
        $this->assertStringStartsWith('הכתובת הזאת אינה פרופיל שולח בחשבון Maven Mails', (string) $result['error']);
        $this->assertSame(self::STORED, $this->options['maven_mails_settings'], 'the previous setting stays');
    }

    public function test_a_verified_domain_alone_is_not_enough_another_address_on_it_is_rejected(): void
    {
        Functions\expect('update_option')->never();

        $result = $this->settings($this->sendersExecutor([['key' => 'noreply', 'address' => 'no-reply@example.com']]))
            ->save($this->input(['from' => 'shop@example.com']));

        $this->assertFalse($result['saved']);
    }

    public function test_an_api_failure_while_checking_the_sender_rejects_the_save(): void
    {
        Functions\expect('update_option')->never();
        $executor = new ScriptedExecutor([ScriptedExecutor::apiError('unauthorized', 401)]);

        $result = $this->settings($executor)->save($this->input());

        $this->assertFalse($result['saved']);
        $this->assertStringContainsString('unauthorized', $result['error']);
    }

    public function test_an_invalid_from_address_or_url_is_rejected_without_calling_the_api(): void
    {
        Functions\expect('update_option')->never();
        $executor = $this->sendersExecutor([['key' => 'shop', 'address' => 'shop@example.com']]);
        $settings = $this->settings($executor);

        $this->assertFalse($settings->save($this->input(['from' => 'not-an-address']))['saved']);
        $this->assertFalse($settings->save($this->input(['api_url' => 'ftp://nope']))['saved']);
        $this->assertSame([], $executor->requests);
    }

    public function test_a_blank_api_key_keeps_the_stored_key(): void
    {
        $saved = null;
        Functions\expect('update_option')->once()->andReturnUsing(function (string $name, $value) use (&$saved) {
            $saved = $value;

            return true;
        });
        $executor = $this->sendersExecutor([['key' => 'shop', 'address' => 'shop@example.com']]);

        $result = $this->settings($executor)->save($this->input(['api_key' => '']));

        $this->assertTrue($result['saved']);
        $this->assertSame('old_key_secret', $saved['api_key']);
        $this->assertSame('Bearer old_key_secret', $executor->requests[0]['headers']['authorization']);
    }

    public function test_a_first_save_without_any_key_is_rejected(): void
    {
        $this->options = [];
        Functions\expect('update_option')->never();

        $result = $this->settings($this->sendersExecutor([]))->save($this->input(['api_key' => '']));

        $this->assertFalse($result['saved']);
    }

    public function test_the_form_never_prints_the_stored_api_key(): void
    {
        Functions\stubs([
            'esc_attr' => null, 'esc_html' => null, 'esc_url' => null, 'admin_url' => 'https://wp.test/wp-admin/admin-post.php',
            'wp_nonce_field' => '', 'wp_create_nonce' => 'nonce', 'wp_get_current_user' => (object) ['user_email' => 'me@site.test'],
        ]);

        ob_start();
        $this->settings($this->sendersExecutor([]))->render_form_fields();
        $html = ob_get_clean();

        $this->assertStringContainsString('https://old.test', $html);
        $this->assertStringContainsString('old@old.test', $html);
        $this->assertStringNotContainsString('old_key_secret', $html);
        $this->assertMatchesRegularExpression('/type="password"[^>]*value=""/', $html);
    }

    public function test_the_test_mail_is_sent_directly_through_send(): void
    {
        $executor = new ScriptedExecutor([ScriptedExecutor::json(['id' => 'msg_9', 'status' => 'queued'], 202)]);

        $result = $this->settings($executor)->send_test('admin@example.org');

        $this->assertSame(true, $result['ok']);
        $this->assertSame('msg_9', $result['message']);
        $body = $executor->bodyOf(0);
        $this->assertSame(['admin@example.org'], $body['to']);
        $this->assertSame(self::STORED['from'], $body['from']);
    }

    public function test_a_failed_test_mail_reports_the_api_error_code(): void
    {
        $executor = new ScriptedExecutor([ScriptedExecutor::apiError('domain_not_verified', 422)]);

        $result = $this->settings($executor)->send_test('admin@example.org');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('domain_not_verified', $result['message']);
    }

    public function test_a_name_and_an_address_without_angle_brackets_is_saved_as_name_and_address(): void
    {
        $saved = null;
        Functions\expect('update_option')->once()->andReturnUsing(function (string $name, $value) use (&$saved) {
            $saved = $value;

            return true;
        });
        $result = $this->settings($this->sendersExecutor([['key' => 'noreply', 'address' => 'noreply@asianhouse.co.il']]))
            ->save($this->input(['from' => "Asian House\nnoreply@asianhouse.co.il"]));

        $this->assertTrue($result['saved'], (string) $result['error']);
        $this->assertSame('Asian House <noreply@asianhouse.co.il>', $saved['from']);
    }

    public function test_normalize_from_takes_the_usual_ways_people_write_a_sender(): void
    {
        $this->assertSame('Shop <noreply@asianhouse.co.il>', \Maven_Mails_Settings::normalize_from('Shop <noreply@asianhouse.co.il>'));
        $this->assertSame('Shop <noreply@asianhouse.co.il>', \Maven_Mails_Settings::normalize_from('"Shop" <noreply@asianhouse.co.il>'));
        $this->assertSame('Asian House <noreply@asianhouse.co.il>', \Maven_Mails_Settings::normalize_from('Asian House noreply@asianhouse.co.il'));
        $this->assertSame('noreply@asianhouse.co.il', \Maven_Mails_Settings::normalize_from('  noreply@asianhouse.co.il '));
        $this->assertNull(\Maven_Mails_Settings::normalize_from('noreply'));
        $this->assertNull(\Maven_Mails_Settings::normalize_from('Asian House'));
    }

    public function test_connecting_without_a_sender_picks_the_only_profile(): void
    {
        $saved = null;
        Functions\expect('update_option')->once()->andReturnUsing(function (string $name, $value) use (&$saved) {
            $saved = $value;

            return true;
        });
        $executor = new ScriptedExecutor([ScriptedExecutor::json(['data' => [['key' => 'noreply', 'address' => 'noreply@asianhouse.co.il', 'display_name' => 'Asian House', 'reply_to' => null, 'domain' => 'asianhouse.co.il']]])]);
        $result = $this->settings($executor)->save(['api_url' => '', 'api_key' => 'new_key', 'from' => '']);

        $this->assertTrue($result['saved']);
        $this->assertSame('Asian House <noreply@asianhouse.co.il>', $saved['from']);
        $this->assertSame(\Maven_Mails_Settings::DEFAULT_API_URL, $saved['api_url'], 'a blank API URL is Maven\'s');
        $this->assertStringContainsString('נבחרה', (string) $result['message']);
    }

    public function test_connecting_with_several_profiles_saves_the_key_and_asks_to_pick_a_sender(): void
    {
        $saved = null;
        Functions\expect('update_option')->once()->andReturnUsing(function (string $name, $value) use (&$saved) {
            $saved = $value;

            return true;
        });
        $result = $this->settings($this->sendersExecutor([['key' => 'a', 'address' => 'a@shop.test'], ['key' => 'b', 'address' => 'b@shop.test']]))
            ->save($this->input(['from' => '  ']));

        $this->assertTrue($result['saved']);
        $this->assertSame('', $saved['from']);
        $this->assertStringContainsString('בחרו כתובת שולח', (string) $result['message']);
    }

    public function test_until_a_sender_is_chosen_the_plugin_leaves_wp_mail_alone(): void
    {
        $this->options['maven_mails_settings'] = ['api_url' => 'https://mails.test', 'api_key' => 'k', 'from' => ''];
        $settings = $this->settings($this->sendersExecutor([]));

        $this->assertNull($settings->client());
        $this->assertFalse($settings->send_test('me@site.test')['ok']);
    }

    public function test_the_form_lists_the_profiles_with_the_stored_one_selected(): void
    {
        Functions\stubs([
            'esc_attr' => null, 'esc_html' => null, 'esc_url' => null, 'admin_url' => 'https://wp.test/wp-admin/admin-post.php',
            'wp_nonce_field' => '', 'wp_create_nonce' => 'nonce', 'wp_get_current_user' => (object) ['user_email' => 'me@site.test'],
        ]);
        $this->options['maven_mails_settings'] = ['api_url' => 'https://mails.test', 'api_key' => 'k', 'from' => 'Shop <b@shop.test>'];

        ob_start();
        $this->settings($this->sendersExecutor([['key' => 'a', 'address' => 'a@shop.test'], ['key' => 'b', 'address' => 'b@shop.test']]))->render_form_fields();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<select id="mm_from"', $html);
        $this->assertStringContainsString('<option value="Shop <b@shop.test>" selected>', $html);
        $this->assertStringContainsString('<option value="Shop <a@shop.test>">', $html);
        $this->assertStringContainsString('id="mm_test_to"', $html);
        $this->assertStringContainsString('value="me@site.test"', $html);
    }

    public function test_the_form_warns_while_no_sender_is_chosen(): void
    {
        Functions\stubs([
            'esc_attr' => null, 'esc_html' => null, 'esc_url' => null, 'admin_url' => 'https://wp.test/wp-admin/admin-post.php',
            'wp_nonce_field' => '', 'wp_create_nonce' => 'nonce', 'wp_get_current_user' => (object) ['user_email' => 'me@site.test'],
        ]);
        $this->options['maven_mails_settings'] = ['api_url' => 'https://mails.test', 'api_key' => 'k', 'from' => ''];

        ob_start();
        $this->settings($this->sendersExecutor([['key' => 'a', 'address' => 'a@shop.test']]))->render_form_fields();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('עוד לא נבחרה כתובת שולח', $html);
        $this->assertStringNotContainsString('id="mm_test_to"', $html, 'no test mail before a sender is chosen');
    }

    public function test_api_errors_are_explained_in_hebrew_with_their_code(): void
    {
        $text = \Maven_Mails_Settings::explain(new \MediaMaven\Mails\MailsApiException('domain_not_verified', 'x', 403));
        $this->assertStringContainsString('עוד לא אומת', $text);
        $this->assertStringEndsWith('(domain_not_verified)', $text);
    }

    public function test_a_sender_that_is_not_a_profile_lists_the_profiles_of_the_account(): void
    {
        Functions\expect('update_option')->never();
        $result = $this->settings($this->sendersExecutor([['key' => 'noreplay', 'address' => 'noreplay@asianhouse.co.il']]))
            ->save($this->input(['from' => 'noreply@asianhouse.co.il']));
        $this->assertFalse($result['saved']);
        $this->assertStringContainsString('noreplay@asianhouse.co.il', (string) $result['error']);
    }
}
