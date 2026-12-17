<?php
/**
 * Routes wp_mail() through Maven Mails by short-circuiting the `pre_wp_mail` filter.
 */

if (!defined('ABSPATH')) {
    exit;
}

use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;

final class Maven_Mails_Mailer
{
    /** The API's limits, checked here first so a doomed send fails with a clear reason instead of a bare 413/422. */
    public const MAX_ATTACHMENTS = 10;
    public const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    private const RETRY_DELAY_SECONDS = 1;

    /** The only headers the API accepts besides From/To/Cc/Bcc/Reply-To, by canonical spelling. Others are dropped. */
    private const PASSTHROUGH_HEADERS = [
        'list-unsubscribe' => 'List-Unsubscribe',
        'list-unsubscribe-post' => 'List-Unsubscribe-Post',
        'x-entity-ref-id' => 'X-Entity-Ref-ID',
        'in-reply-to' => 'In-Reply-To',
        'references' => 'References',
    ];

    /** @var callable(): ?MailsClient */
    private $clientProvider;
    /** @var callable(int): void */
    private $sleep;
    /** @var (callable(): ?string)|null */
    private $configuredFrom;

    /**
     * @param callable(): ?MailsClient $clientProvider null while the plugin is not configured
     * @param (callable(int): void)|null $sleep waits between the two send attempts
     * @param (callable(): ?string)|null $configuredFrom the sender address of the settings ("a@b.c" or "Name <a@b.c>"):
     *     a wp_mail() `From:` header with another address is sent from this one, because only sender profiles may send
     */
    public function __construct(callable $clientProvider, private readonly Maven_Mails_Log $log, ?callable $sleep = null, ?callable $configuredFrom = null)
    {
        $this->configuredFrom = $configuredFrom;
        $this->clientProvider = $clientProvider;
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function register(): void
    {
        add_filter('pre_wp_mail', [$this, 'intercept'], 10, 2);
    }

    /**
     * `pre_wp_mail` callback. Returns true when Maven Mails accepted the message, false when it did not
     * (after logging why and firing `wp_mail_failed`), and the incoming value untouched when another filter
     * already decided or the plugin is not configured (null lets wp_mail() carry on as usual).
     *
     * @param array{to?: mixed, subject?: mixed, message?: mixed, headers?: mixed, attachments?: mixed} $atts
     */
    public function intercept(?bool $return, array $atts): ?bool
    {
        if ($return !== null) {
            return $return;
        }
        $client = ($this->clientProvider)();
        if ($client === null) {
            return null;
        }

        $email = $this->build_email($atts);
        $failure = $this->attach_files($email, $atts['attachments'] ?? []);
        if ($failure !== null) {
            return $this->fail($atts, $email, $failure[0], ['message' => $failure[1]]);
        }

        return $this->send_with_one_retry($client, $email, $atts);
    }

    /**
     * @param array<string, mixed> $atts
     * @return array<string, mixed>
     */
    private function build_email(array $atts): array
    {
        $email = ['to' => self::split_addresses($atts['to'] ?? []), 'subject' => (string) ($atts['subject'] ?? '')];
        $isHtml = false;

        foreach (self::header_lines($atts['headers'] ?? '') as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if ($value === '') {
                continue;
            }
            match (true) {
                $name === 'content-type' => $isHtml = stripos($value, 'text/html') !== false,
                $name === 'from' => $this->apply_from($email, $value),
                $name === 'cc', $name === 'bcc' => $email[$name] = [...($email[$name] ?? []), ...self::split_addresses($value)],
                $name === 'reply-to' => $email['replyTo'] = [...($email['replyTo'] ?? []), ...self::split_addresses($value)],
                isset(self::PASSTHROUGH_HEADERS[$name]) => $email['headers'][self::PASSTHROUGH_HEADERS[$name]] = $value,
                default => null,
            };
        }
        $email[$isHtml ? 'html' : 'text'] = (string) ($atts['message'] ?? '');

        return $email;
    }

    /**
     * Sets the sender from a `From:` header value. An address other than the configured one (WordPress and
     * WooCommerce fill in their own, e.g. wordpress@host) is replaced by the configured address, keeping the
     * header's display name; without a name the client's configured sender applies.
     *
     * @param array<string, mixed> $email
     */
    private function apply_from(array &$email, string $value): void
    {
        $configured = $this->configuredFrom === null ? null : ($this->configuredFrom)();
        $configuredAddress = $configured === null ? null : Maven_Mails_Settings::address_of($configured);
        if ($configured === null || $configuredAddress === null || Maven_Mails_Settings::address_of($value) === $configuredAddress) {
            $email['from'] = $value;

            return;
        }
        unset($email['from']);
        if (preg_match('/^\s*(.*?)\s*<[^<>]*>\s*$/', $value, $match) === 1 && $match[1] !== '') {
            $email['from'] = $match[1] . ' <' . self::raw_address($configured) . '>';
        }
    }

    /** The address of "a@b.c" or "Name <a@b.c>" as written (its case is kept). */
    private static function raw_address(string $from): string
    {
        return preg_match('/<([^<>]*)>\s*$/', $from, $match) === 1 ? trim($match[1]) : trim($from);
    }

    /**
     * Reads the local files wp_mail() was given (WooCommerce and form plugins pass paths, not content) into
     * base64 attachments. Count and total decoded size are checked from file metadata first, so an oversized
     * file is never loaded into memory and the API is never called for it.
     *
     * @param array<string, mixed> $email gets `attachments`
     * @return array{0: string, 1: string}|null [reason, explanation] when the attachments cannot be sent
     */
    private function attach_files(array &$email, mixed $attachments): ?array
    {
        $files = self::attachment_files($attachments);
        if ($files === []) {
            return null;
        }
        if (count($files) > self::MAX_ATTACHMENTS) {
            return ['too_many_attachments', sprintf('%d attachments given, at most %d are allowed.', count($files), self::MAX_ATTACHMENTS)];
        }

        $total = 0;
        foreach ($files as [, $path]) {
            $size = is_file($path) && is_readable($path) ? filesize($path) : false;
            if ($size === false) {
                return ['attachment_unreadable', "Attachment file cannot be read: $path"];
            }
            $total += $size;
            if ($total > self::MAX_ATTACHMENT_BYTES) {
                return ['attachment_too_large', sprintf('Attachments total over %d bytes (limit %d), last file: %s', $total, self::MAX_ATTACHMENT_BYTES, $path)];
            }
        }

        foreach ($files as [$name, $path]) {
            $content = file_get_contents($path);
            if ($content === false) {
                return ['attachment_unreadable', "Attachment file cannot be read: $path"];
            }
            $mime = function_exists('mime_content_type') ? mime_content_type($path) : false;
            $email['attachments'][] = [
                'filename' => $name ?? basename($path),
                'content' => base64_encode($content),
                'contentType' => $mime !== false ? $mime : 'application/octet-stream',
            ];
        }

        return null;
    }

    /**
     * wp_mail() takes a list of paths, a name => path map, or a newline separated string.
     *
     * @return list<array{0: ?string, 1: string}> [filename or null, path]
     */
    private static function attachment_files(mixed $attachments): array
    {
        if (is_string($attachments)) {
            $attachments = explode("\n", str_replace("\r\n", "\n", $attachments));
        }
        $files = [];
        foreach (is_array($attachments) ? $attachments : [] as $name => $path) {
            if (is_string($path) && $path !== '') {
                $files[] = [is_string($name) && $name !== '' ? $name : null, $path];
            }
        }

        return $files;
    }

    /** @param array<string, mixed> $atts */
    private function send_with_one_retry(MailsClient $client, array $email, array $atts): bool
    {
        // One key for both attempts: if the first reached the API but its reply was lost, the retry replays it instead of mailing twice.
        $idempotencyKey = bin2hex(random_bytes(16));
        $failure = null;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $client->send($email, $idempotencyKey);

                return true;
            } catch (MailsApiException $error) {
                $failure = ['errorCode' => $error->errorCode, 'httpStatus' => $error->httpStatus, 'requestId' => $error->requestId, 'message' => $error->getMessage()];
                if (!$error->retryable) {
                    break;
                }
            } catch (\Throwable $error) {
                // Not an API reply (e.g. a body that cannot be JSON encoded); repeating it cannot help.
                $failure = ['errorCode' => 'unexpected_error', 'message' => $error->getMessage()];
                break;
            }
            if ($attempt === 1) {
                ($this->sleep)(self::RETRY_DELAY_SECONDS);
            }
        }

        return $this->fail($atts, $email, 'send_failed', $failure ?? []);
    }

    /**
     * @param array<string, mixed> $atts
     * @param array<string, mixed> $email
     * @param array<string, mixed> $details
     */
    private function fail(array $atts, array $email, string $reason, array $details): false
    {
        $this->log->record($reason, [
            'subject' => $email['subject'] ?? '',
            'to' => $email['to'][0] ?? '',
        ] + $details);

        $code = $details['errorCode'] ?? $reason;
        do_action('wp_mail_failed', new WP_Error('wp_mail_failed', sprintf('Maven Mails: %s (%s)', $code, $details['message'] ?? $reason), $atts));

        return false;
    }

    /** @return list<string> */
    private static function header_lines(mixed $headers): array
    {
        $lines = is_array($headers) ? $headers : preg_split('/\r\n|\r|\n/', (string) $headers);

        return array_values(array_filter(array_map('trim', array_map('strval', $lines)), static fn (string $line) => $line !== ''));
    }

    /**
     * Splits "a@x, Name <b@x>" into single addresses (commas inside quotes or angle brackets do not split).
     *
     * @return list<string>
     */
    private static function split_addresses(mixed $value): array
    {
        $parts = [];
        foreach (is_array($value) ? $value : [$value] as $chunk) {
            $current = '';
            $quoted = false;
            $angle = false;
            foreach (str_split((string) $chunk) as $char) {
                if ($char === '"') {
                    $quoted = !$quoted;
                } elseif (!$quoted && $char === '<') {
                    $angle = true;
                } elseif (!$quoted && $char === '>') {
                    $angle = false;
                }
                if ($char === ',' && !$quoted && !$angle) {
                    $parts[] = $current;
                    $current = '';

                    continue;
                }
                $current .= $char;
            }
            $parts[] = $current;
        }

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part) => $part !== ''));
    }
}
