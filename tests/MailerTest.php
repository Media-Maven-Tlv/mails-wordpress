<?php

declare(strict_types=1);

namespace MediaMaven\MailsWp\Tests;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use MediaMaven\Mails\MailsClient;

final class MailerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var array<string, mixed> in-memory wp_options */
    private array $options = [];
    /** @var list<string> files to delete */
    private array $tmpFiles = [];
    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->options = [];
        $this->sleeps = [];
        Functions\when('get_option')->alias(fn (string $name, $default = false) => $this->options[$name] ?? $default);
        Functions\when('update_option')->alias(function (string $name, $value) {
            $this->options[$name] = $value;

            return true;
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        Monkey\tearDown();
        parent::tearDown();
    }

    private function mailer(ScriptedExecutor $executor, string $configuredFrom = 'Shop <shop@example.com>'): \Maven_Mails_Mailer
    {
        $client = new MailsClient('https://mails.test', 'key_1', $configuredFrom, $executor);

        return new \Maven_Mails_Mailer(fn () => $client, new \Maven_Mails_Log(fn () => $client), function (int $seconds): void {
            $this->sleeps[] = $seconds;
        }, fn () => $configuredFrom);
    }

    private function tmpFile(string $contents, string $name = 'file.txt'): string
    {
        $path = sys_get_temp_dir() . '/mm_' . bin2hex(random_bytes(4)) . '_' . $name;
        file_put_contents($path, $contents);
        $this->tmpFiles[] = $path;

        return $path;
    }

    private function sparseFile(int $bytes): string
    {
        $path = $this->tmpFile('');
        $handle = fopen($path, 'r+');
        ftruncate($handle, $bytes);
        fclose($handle);

        return $path;
    }

    private function ok(): ScriptedExecutor
    {
        return new ScriptedExecutor([ScriptedExecutor::json(['id' => 'msg_1', 'status' => 'queued'], 202)]);
    }

    /** @return list<array<string, mixed>> */
    private function failures(): array
    {
        return $this->options['maven_mails_failures'] ?? [];
    }

    public function test_plain_text_mail_is_sent_with_the_mapped_fields(): void
    {
        $executor = $this->ok();

        $result = $this->mailer($executor)->intercept(null, [
            'to' => 'Dana <dana@example.org>, lee@example.org',
            'subject' => 'Order 42',
            'message' => 'Thanks!',
            'headers' => '',
            'attachments' => [],
        ]);

        $this->assertTrue($result);
        $this->assertCount(1, $executor->requests);
        $this->assertSame('POST', $executor->requests[0]['method']);
        $this->assertSame('https://mails.test/v1/emails', $executor->requests[0]['url']);
        $body = $executor->bodyOf(0);
        $this->assertSame(['Dana <dana@example.org>', 'lee@example.org'], $body['to']);
        $this->assertSame('Order 42', $body['subject']);
        $this->assertSame('Thanks!', $body['text']);
        $this->assertArrayNotHasKey('html', $body);
        $this->assertSame('Shop <shop@example.com>', $body['from']);
        $this->assertArrayNotHasKey('attachments', $body);
    }

    public function test_commas_inside_quoted_display_names_do_not_split_recipients(): void
    {
        $executor = $this->ok();

        $this->mailer($executor)->intercept(null, ['to' => '"Doe, Jane" <jane@example.org>', 'subject' => 's', 'message' => 'm']);

        $this->assertSame(['"Doe, Jane" <jane@example.org>'], $executor->bodyOf(0)['to']);
    }

    public function test_header_string_is_parsed_into_html_from_cc_bcc_reply_to_and_allowed_headers(): void
    {
        $executor = $this->ok();
        $headers = "Content-Type: text/html; charset=UTF-8\r\nFrom: Acme <hi@acme.test>\r\nCc: a@example.org, b@example.org\r\n"
            . "Bcc: c@example.org\r\nReply-To: Support <help@acme.test>\r\nList-Unsubscribe: <https://acme.test/u>\r\nX-Mailer: Foo\r\nMIME-Version: 1.0";

        $this->mailer($executor)->intercept(null, ['to' => ['x@example.org'], 'subject' => 's', 'message' => '<b>hi</b>', 'headers' => $headers]);

        $body = $executor->bodyOf(0);
        $this->assertSame('<b>hi</b>', $body['html']);
        $this->assertArrayNotHasKey('text', $body);
        $this->assertSame('Acme <shop@example.com>', $body['from']); // the header's name, the configured address
        $this->assertSame(['a@example.org', 'b@example.org'], $body['cc']);
        $this->assertSame(['c@example.org'], $body['bcc']);
        $this->assertSame(['Support <help@acme.test>'], $body['reply_to']);
        // The API only accepts an allow-list of headers; anything else (X-Mailer, MIME-Version) is dropped, not sent.
        $this->assertSame(['List-Unsubscribe' => '<https://acme.test/u>'], $body['headers']);
    }

    public function test_a_from_header_with_another_address_gets_the_configured_address_and_keeps_its_name(): void
    {
        $executor = $this->ok();

        // WooCommerce sends "From: <store name> <wordpress@host>"; the sender must be a Maven Mails profile.
        $this->mailer($executor)->intercept(null, ['to' => ['a@b.test'], 'subject' => 's', 'message' => 'm', 'headers' => "From: WooCommerce Store <wordpress@host.test>\r\n"]);
        $this->mailer($executor)->intercept(null, ['to' => ['a@b.test'], 'subject' => 's', 'message' => 'm', 'headers' => ['From: "Acme, Inc." <wordpress@host.test>']]);

        $this->assertSame('WooCommerce Store <shop@example.com>', $executor->bodyOf(0)['from']);
        $this->assertSame('"Acme, Inc." <shop@example.com>', $executor->bodyOf(1)['from']);
    }

    public function test_a_from_header_with_the_configured_address_is_kept_whatever_its_case(): void
    {
        $executor = $this->ok();

        $this->mailer($executor)->intercept(null, ['to' => ['a@b.test'], 'subject' => 's', 'message' => 'm', 'headers' => 'From: Shop Team <SHOP@Example.com>']);

        $this->assertSame('Shop Team <SHOP@Example.com>', $executor->bodyOf(0)['from']);
    }

    public function test_a_bare_from_header_with_another_address_falls_back_to_the_configured_sender(): void
    {
        $executor = $this->ok();

        $this->mailer($executor)->intercept(null, ['to' => ['a@b.test'], 'subject' => 's', 'message' => 'm', 'headers' => 'From: wordpress@host.test']);

        $this->assertSame('Shop <shop@example.com>', $executor->bodyOf(0)['from']);
    }

    public function test_header_array_is_accepted_too(): void
    {
        $executor = $this->ok();

        $this->mailer($executor)->intercept(null, [
            'to' => 'x@example.org', 'subject' => 's', 'message' => 'm',
            'headers' => ['Content-Type: text/html', 'Cc: a@example.org', 'Reply-To: r@example.org'],
        ]);

        $body = $executor->bodyOf(0);
        $this->assertSame('m', $body['html']);
        $this->assertSame(['a@example.org'], $body['cc']);
        $this->assertSame(['r@example.org'], $body['reply_to']);
    }

    public function test_attachments_given_as_local_paths_are_read_and_base64_encoded(): void
    {
        $executor = $this->ok();
        $path = $this->tmpFile('hello pdf', 'invoice.txt');

        $this->mailer($executor)->intercept(null, [
            'to' => 'x@example.org', 'subject' => 's', 'message' => 'm',
            'attachments' => [$path, 'custom-name.txt' => $this->tmpFile('second')],
        ]);

        $attachments = $executor->bodyOf(0)['attachments'];
        $this->assertCount(2, $attachments);
        $this->assertSame(basename($path), $attachments[0]['filename']);
        $this->assertSame(base64_encode('hello pdf'), $attachments[0]['content']);
        $this->assertSame('text/plain', $attachments[0]['content_type']);
        $this->assertSame('custom-name.txt', $attachments[1]['filename']);
        $this->assertSame(base64_encode('second'), $attachments[1]['content']);
    }

    public function test_attachments_over_the_size_limit_are_blocked_before_the_api_is_called_and_logged(): void
    {
        $executor = $this->ok();
        $big = $this->sparseFile(10 * 1024 * 1024 + 1);
        Actions\expectDone('wp_mail_failed')->once()->with(\Mockery::type(\WP_Error::class));

        $result = $this->mailer($executor)->intercept(null, [
            'to' => 'x@example.org', 'subject' => 'Report', 'message' => 'm', 'attachments' => [$big],
        ]);

        $this->assertFalse($result);
        $this->assertSame([], $executor->requests, 'the API must not be called');
        $this->assertCount(1, $this->failures());
        $this->assertSame('attachment_too_large', $this->failures()[0]['reason']);
        $this->assertSame('Report', $this->failures()[0]['subject']);
        $this->assertSame('x@example.org', $this->failures()[0]['to']);
    }

    public function test_the_size_limit_counts_all_attachments_together(): void
    {
        $executor = $this->ok();
        $half = 5 * 1024 * 1024 + 1;
        Actions\expectDone('wp_mail_failed')->once();

        $result = $this->mailer($executor)->intercept(null, [
            'to' => 'x@example.org', 'subject' => 's', 'message' => 'm',
            'attachments' => [$this->sparseFile($half), $this->sparseFile($half)],
        ]);

        $this->assertFalse($result);
        $this->assertSame([], $executor->requests);
        $this->assertSame('attachment_too_large', $this->failures()[0]['reason']);
    }

    public function test_attachments_exactly_at_the_size_limit_are_sent(): void
    {
        $executor = $this->ok();

        $result = $this->mailer($executor)->intercept(null, [
            'to' => 'x@example.org', 'subject' => 's', 'message' => 'm', 'attachments' => [$this->sparseFile(10 * 1024 * 1024)],
        ]);

        $this->assertTrue($result);
        $this->assertCount(1, $executor->requests);
    }

    public function test_more_than_ten_attachments_are_blocked_before_the_api_is_called_and_logged(): void
    {
        $executor = $this->ok();
        $files = array_map(fn (int $i) => $this->tmpFile("f$i", "f$i.txt"), range(1, 11));
        Actions\expectDone('wp_mail_failed')->once();

        $result = $this->mailer($executor)->intercept(null, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm', 'attachments' => $files]);

        $this->assertFalse($result);
        $this->assertSame([], $executor->requests);
        $this->assertSame('too_many_attachments', $this->failures()[0]['reason']);
    }

    public function test_an_unreadable_attachment_fails_with_a_logged_reason(): void
    {
        $executor = $this->ok();
        Actions\expectDone('wp_mail_failed')->once();

        $result = $this->mailer($executor)->intercept(null, [
            'to' => 'x@example.org', 'subject' => 's', 'message' => 'm', 'attachments' => ['/nonexistent/nope.pdf'],
        ]);

        $this->assertFalse($result);
        $this->assertSame([], $executor->requests);
        $this->assertSame('attachment_unreadable', $this->failures()[0]['reason']);
        $this->assertStringContainsString('nope.pdf', $this->failures()[0]['message']);
    }

    public function test_a_retryable_api_failure_is_retried_once_with_the_same_idempotency_key(): void
    {
        $executor = new ScriptedExecutor([
            ScriptedExecutor::apiError('service_unavailable', 503),
            ScriptedExecutor::json(['id' => 'msg_1', 'status' => 'queued'], 202),
        ]);

        $result = $this->mailer($executor)->intercept(null, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm']);

        $this->assertTrue($result);
        $this->assertCount(2, $executor->requests);
        $key = $executor->requests[0]['headers']['idempotency-key'];
        $this->assertNotSame('', $key);
        $this->assertSame($key, $executor->requests[1]['headers']['idempotency-key']);
        $this->assertSame([1], $this->sleeps);
        $this->assertSame([], $this->failures());
    }

    public function test_when_the_retry_fails_too_the_original_error_code_is_logged_and_the_failure_is_signalled(): void
    {
        $executor = new ScriptedExecutor([ScriptedExecutor::apiError('service_unavailable', 503)]);
        Actions\expectDone('wp_mail_failed')->once()->with(\Mockery::on(
            fn ($error) => $error instanceof \WP_Error && str_contains($error->get_error_message(), 'service_unavailable'),
        ));

        $result = $this->mailer($executor)->intercept(null, ['to' => 'x@example.org', 'subject' => 'Hi', 'message' => 'm']);

        $this->assertFalse($result);
        $this->assertCount(2, $executor->requests, 'exactly one retry');
        $failure = $this->failures()[0];
        $this->assertSame('send_failed', $failure['reason']);
        $this->assertSame('service_unavailable', $failure['errorCode']);
        $this->assertSame(503, $failure['httpStatus']);
    }

    public function test_a_non_retryable_api_failure_is_not_retried_but_is_logged_with_its_code(): void
    {
        $executor = new ScriptedExecutor([ScriptedExecutor::apiError('domain_not_verified', 422)]);
        Actions\expectDone('wp_mail_failed')->once();

        $result = $this->mailer($executor)->intercept(null, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm']);

        $this->assertFalse($result);
        $this->assertCount(1, $executor->requests);
        $this->assertSame([], $this->sleeps);
        $this->assertSame('domain_not_verified', $this->failures()[0]['errorCode']);
        $this->assertSame(422, $this->failures()[0]['httpStatus']);
    }

    public function test_a_transport_failure_is_retried_as_retryable(): void
    {
        $executor = new ScriptedExecutor([new \MediaMaven\Mails\TransportException('timeout', 28)]);
        Actions\expectDone('wp_mail_failed')->once();

        $this->assertFalse($this->mailer($executor)->intercept(null, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm']));

        $this->assertCount(2, $executor->requests);
        $this->assertSame('network_error', $this->failures()[0]['errorCode']);
    }

    public function test_the_failure_log_keeps_only_the_most_recent_entries(): void
    {
        $log = new \Maven_Mails_Log(fn () => null);
        for ($i = 1; $i <= 60; $i++) {
            $log->record('send_failed', ['subject' => "s$i"]);
        }

        $recent = $log->recent();
        $this->assertCount(50, $recent);
        $this->assertSame('s60', $recent[0]['subject'], 'newest first');
        $this->assertSame('s11', $recent[49]['subject']);
    }

    public function test_a_result_decided_by_another_filter_is_respected(): void
    {
        $executor = $this->ok();

        $this->assertTrue($this->mailer($executor)->intercept(true, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm']));
        $this->assertFalse($this->mailer($executor)->intercept(false, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm']));
        $this->assertSame([], $executor->requests);
    }

    public function test_an_unconfigured_plugin_leaves_wp_mail_alone(): void
    {
        $mailer = new \Maven_Mails_Mailer(fn () => null, new \Maven_Mails_Log(fn () => null), fn () => null);

        $this->assertNull($mailer->intercept(null, ['to' => 'x@example.org', 'subject' => 's', 'message' => 'm']));
    }

    public function test_it_registers_on_pre_wp_mail(): void
    {
        $mailer = $this->mailer($this->ok());
        Monkey\Filters\expectAdded('pre_wp_mail')->once()->with([$mailer, 'intercept'], 10, 2);

        $mailer->register();
    }
}
