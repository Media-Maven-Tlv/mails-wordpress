<?php
/**
 * Settings → Maven Mails: API URL, API key, sender address, a test-mail button.
 * Saving is refused unless the sender's domain is verified in the Maven Mails account.
 */

if (!defined('ABSPATH')) {
    exit;
}

use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;
use MediaMaven\Mails\NativeCurlExecutor;

final class Maven_Mails_Settings
{
    public const OPTION = 'maven_mails_settings';
    public const PAGE_SLUG = 'maven-mails';
    private const NOTICE_TRANSIENT = 'maven_mails_notice';

    /**
     * HTTP budget per request to the API. wp_mail() runs inside page requests (WooCommerce sends order mail
     * during checkout) and the mailer makes up to two attempts, so the worst case is about 2 x 12 s plus the
     * 1 s retry delay = 25 s, comfortably under PHP's common 30 s max_execution_time default, down from 61 s
     * with the library defaults (10 s / 30 s). Raise them for very large attachments on slow links, but keep
     * 2x + 1 under your host's max_execution_time.
     */
    public const HTTP_CONNECT_TIMEOUT_SECONDS = 5;
    public const HTTP_TIMEOUT_SECONDS = 12;

    /** @var callable(string, string, ?string): MailsClient */
    private $clientFactory;

    /** @param (callable(string, string, ?string): MailsClient)|null $clientFactory for tests; defaults to a real client */
    public function __construct(?callable $clientFactory = null)
    {
        $this->clientFactory = $clientFactory ?? static fn (string $url, string $key, ?string $from): MailsClient => new MailsClient(
            $url,
            $key,
            $from,
            new NativeCurlExecutor(self::HTTP_CONNECT_TIMEOUT_SECONDS, self::HTTP_TIMEOUT_SECONDS),
        );
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_post_maven_mails_save', [$this, 'handle_save']);
        add_action('wp_ajax_maven_mails_test', [$this, 'handle_test']);
    }

    /** @return array{api_url: string, api_key: string, from: string} */
    public function get(): array
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'api_url' => (string) ($stored['api_url'] ?? ''),
            'api_key' => (string) ($stored['api_key'] ?? ''),
            'from' => (string) ($stored['from'] ?? ''),
        ];
    }

    /** The client for the saved settings, or null while the plugin is not configured. */
    public function client(): ?MailsClient
    {
        $settings = $this->get();
        if ($settings['api_url'] === '' || $settings['api_key'] === '') {
            return null;
        }

        return ($this->clientFactory)($settings['api_url'], $settings['api_key'], $settings['from'] ?: null);
    }

    /**
     * Validates and stores the settings. Nothing is written (no update_option call) unless the sender's
     * domain is listed by the API with status "verified", checked with the submitted credentials.
     * A blank API key keeps the stored one.
     *
     * @param array<string, mixed> $input api_url, api_key, from
     * @return array{saved: bool, error: ?string}
     */
    public function save(array $input): array
    {
        $url = rtrim(trim((string) ($input['api_url'] ?? '')), '/');
        $key = trim((string) ($input['api_key'] ?? ''));
        $from = trim((string) ($input['from'] ?? ''));
        if ($key === '') {
            $key = $this->get()['api_key'];
        }

        if (preg_match('#^https?://[^\s/]+#i', $url) !== 1) {
            return self::rejected('כתובת ה-API אינה תקינה (נדרש http או https).');
        }
        if ($key === '') {
            return self::rejected('חסר מפתח API.');
        }
        $domain = self::domain_of($from);
        if ($domain === null) {
            return self::rejected('כתובת השולח אינה תקינה.');
        }

        try {
            $domains = ($this->clientFactory)($url, $key, $from)->listDomains();
        } catch (MailsApiException $error) {
            return self::rejected(sprintf('לא ניתן לאמת את הדומיין מול Maven Mails (%s: %s). ההגדרות לא נשמרו.', $error->errorCode, $error->getMessage()));
        }

        foreach ($domains as $candidate) {
            if (strtolower((string) $candidate['name']) === $domain && $candidate['status'] === 'verified') {
                update_option(self::OPTION, ['api_url' => $url, 'api_key' => $key, 'from' => $from]);

                return ['saved' => true, 'error' => null];
            }
        }

        return self::rejected(sprintf('הדומיין השולח אינו מאומת: %s. הגדרות ה-DNS של הדומיין צריכות להיות מאומתות ב-Maven Mails לפני השמירה.', $domain));
    }

    /** @return array{ok: bool, message: string} on success the message is the new message id */
    public function send_test(string $to): array
    {
        $client = $this->client();
        if ($client === null) {
            return ['ok' => false, 'message' => 'התוסף עדיין לא הוגדר.'];
        }
        try {
            $result = $client->send([
                'to' => [$to],
                'subject' => 'Maven Mails - מייל בדיקה',
                'text' => 'אם קיבלת הודעה זו, החיבור ל-Maven Mails פועל.',
            ]);
        } catch (MailsApiException $error) {
            return ['ok' => false, 'message' => $error->errorCode . ': ' . $error->getMessage()];
        }

        return ['ok' => true, 'message' => $result['id']];
    }

    public function add_menu(): void
    {
        add_options_page('Maven Mails', 'Maven Mails', 'manage_options', self::PAGE_SLUG, [$this, 'render_page']);
    }

    public function handle_save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('אין הרשאה.', '', ['response' => 403]);
        }
        check_admin_referer('maven_mails_save');
        $result = $this->save(wp_unslash($_POST['maven_mails'] ?? []));
        set_transient(self::NOTICE_TRANSIENT, $result['saved'] ? ['success', 'ההגדרות נשמרו.'] : ['error', (string) $result['error']], 60);
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE_SLUG));
        exit;
    }

    public function handle_test(): void
    {
        check_ajax_referer('maven_mails_test');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'אין הרשאה.'], 403);
        }
        $user = wp_get_current_user();
        $result = $this->send_test((string) $user->user_email);
        $result['ok'] ? wp_send_json_success($result) : wp_send_json_error($result);
    }

    public function render_page(): void
    {
        echo '<div class="wrap" dir="rtl"><h1>Maven Mails</h1>';
        $notice = get_transient(self::NOTICE_TRANSIENT);
        if (is_array($notice)) {
            delete_transient(self::NOTICE_TRANSIENT);
            printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($notice[0]), esc_html($notice[1]));
        }
        $this->render_form_fields();
        echo '</div>';
    }

    /** The settings form. The stored API key is never printed: its field is always empty. */
    public function render_form_fields(): void
    {
        $settings = $this->get();
        $hasKey = $settings['api_key'] !== '';
        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));
        echo '<input type="hidden" name="action" value="maven_mails_save">';
        wp_nonce_field('maven_mails_save');
        echo '<table class="form-table" role="presentation">';
        printf(
            '<tr><th><label for="mm_api_url">כתובת ה-API</label></th><td><input id="mm_api_url" class="regular-text" type="url" name="maven_mails[api_url]" value="%s"></td></tr>',
            esc_attr($settings['api_url']),
        );
        printf(
            '<tr><th><label for="mm_api_key">מפתח API</label></th><td><input id="mm_api_key" class="regular-text" type="password" name="maven_mails[api_key]" value="" autocomplete="new-password" placeholder="%s"></td></tr>',
            esc_attr($hasKey ? 'שמור. השאר ריק כדי לא לשנות' : ''),
        );
        printf(
            '<tr><th><label for="mm_from">כתובת שולח</label></th><td><input id="mm_from" class="regular-text" type="text" name="maven_mails[from]" value="%s"></td></tr>',
            esc_attr($settings['from']),
        );
        echo '</table><p><button type="submit" class="button button-primary">שמור</button> ';
        if ($hasKey) {
            printf(
                '<button type="button" class="button" id="mm_test" data-nonce="%s" data-url="%s">שלח מייל בדיקה</button> <span id="mm_test_result"></span>',
                esc_attr(wp_create_nonce('maven_mails_test')),
                esc_url(admin_url('admin-ajax.php')),
            );
        }
        echo '</p></form>';
        if ($hasKey) {
            echo <<<'HTML'
<script>
document.getElementById('mm_test').addEventListener('click', function (e) {
    var b = e.currentTarget, out = document.getElementById('mm_test_result');
    out.textContent = '...';
    fetch(b.dataset.url, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams({action: 'maven_mails_test', _wpnonce: b.dataset.nonce})})
        .then(function (r) { return r.json(); })
        .then(function (r) { out.textContent = r.success ? 'נשלח (' + r.data.message + ')' : 'נכשל: ' + (r.data && r.data.message); })
        .catch(function () { out.textContent = 'נכשל'; });
});
</script>
HTML;
        }
    }

    /** The lower-cased domain of "a@b.c" or "Name <a@b.c>", or null when it is not an address. */
    private static function domain_of(string $from): ?string
    {
        $address = preg_match('/<([^<>]*)>\s*$/', $from, $match) === 1 ? trim($match[1]) : $from;

        return preg_match('/^[^@\s<>]+@([^@\s<>]+\.[^@\s<>]+)$/', $address, $parts) === 1 ? strtolower($parts[1]) : null;
    }

    /** @return array{saved: false, error: string} */
    private static function rejected(string $error): array
    {
        return ['saved' => false, 'error' => $error];
    }
}
