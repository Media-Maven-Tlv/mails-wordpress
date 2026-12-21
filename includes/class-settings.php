<?php
/**
 * Settings → Maven Mails: paste the API key and connect (the API URL is Maven's by default), then pick
 * the sender from the account's sender profiles, and send a test mail to any address.
 * A sender is saved only if it is a sender profile in the Maven Mails account.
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
    /** Maven's own Maven Mails; the field still takes another (a staging install). */
    public const DEFAULT_API_URL = 'https://mails.maven-dev.co.il';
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
            'api_url' => (string) ($stored['api_url'] ?? '') ?: self::DEFAULT_API_URL,
            'api_key' => (string) ($stored['api_key'] ?? ''),
            'from' => (string) ($stored['from'] ?? ''),
        ];
    }

    /**
     * The client that sends the site's mail, or null until the plugin is connected and a sender is
     * chosen: until then wp_mail() goes on as before (the mailer lets it), so nothing is lost while
     * the sender is being picked.
     */
    public function client(): ?MailsClient
    {
        return $this->get()['from'] === '' ? null : $this->connection();
    }

    /** A client for the saved key, sender or not (enough to read the profiles); null without a key. */
    private function connection(): ?MailsClient
    {
        $settings = $this->get();
        if ($settings['api_url'] === '' || $settings['api_key'] === '') {
            return null;
        }

        return ($this->clientFactory)($settings['api_url'], $settings['api_key'], $settings['from'] ?: null);
    }

    /**
     * Validates and stores the settings, after checking the key against the API (its sender profiles).
     * A blank API key keeps the stored one; a blank API URL is Maven's. The sender:
     * - given: saved only if it is exactly (case-insensitive) one of the account's profiles;
     * - not given and the account has one profile: that profile;
     * - not given otherwise: the connection is saved and the screen asks to pick one.
     * Nothing is written (no update_option call) when the key or the given sender is refused.
     *
     * @param array<string, mixed> $input api_url, api_key, from
     * @return array{saved: bool, error: ?string, message?: string}
     */
    public function save(array $input): array
    {
        $url = rtrim(trim((string) ($input['api_url'] ?? '')), '/') ?: self::DEFAULT_API_URL;
        $key = trim((string) ($input['api_key'] ?? ''));
        $from = trim((string) ($input['from'] ?? ''));
        if ($key === '') {
            $key = $this->get()['api_key'];
        }

        if (preg_match('#^https?://[^\s/]+#i', $url) !== 1) {
            return self::rejected('כתובת ה-API אינה תקינה (נדרש http או https).');
        }
        if ($key === '') {
            return self::rejected('חסר מפתח API. העתיקו אותו מ-Maven Mails: מפתחות API, יצירת מפתח.');
        }
        $address = null;
        if ($from !== '') {
            $from = self::normalize_from($from);
            $address = $from === null ? null : self::address_of($from);
            if ($address === null) {
                return self::rejected('לא נמצאה כתובת מייל בשדה כתובת שולח. כתבו למשל: Shop <noreply@your-domain.co.il>');
            }
        }

        try {
            $senders = ($this->clientFactory)($url, $key, null)->listSenders();
        } catch (MailsApiException $error) {
            return self::rejected(sprintf('לא ניתן להתחבר ל-Maven Mails עם המפתח הזה: %s ההגדרות לא נשמרו.', self::explain($error)));
        }

        if ($address === null) {
            if (count($senders) === 1) {
                update_option(self::OPTION, ['api_url' => $url, 'api_key' => $key, 'from' => self::from_line($senders[0])]);

                return ['saved' => true, 'error' => null, 'message' => 'מחובר. כתובת השולח היחידה בחשבון נבחרה: ' . self::from_line($senders[0])];
            }
            update_option(self::OPTION, ['api_url' => $url, 'api_key' => $key, 'from' => '']);

            return ['saved' => true, 'error' => null, 'message' => $senders === []
                ? 'מחובר, אבל בחשבון עוד אין פרופילי שולח. הוסיפו פרופיל ב-Maven Mails (דומיינים, הדומיין, פרופילי שולח), ואז בחרו אותו כאן.'
                : 'מחובר. עכשיו בחרו כתובת שולח מהרשימה ושמרו.'];
        }

        foreach ($senders as $candidate) {
            if (strtolower((string) $candidate['address']) === $address) {
                update_option(self::OPTION, ['api_url' => $url, 'api_key' => $key, 'from' => $from]);

                return ['saved' => true, 'error' => null, 'message' => 'ההגדרות נשמרו.'];
            }
        }

        $known = array_slice(array_map(static fn (array $candidate) => (string) $candidate['address'], $senders), 0, 5);

        return self::rejected($known === []
            ? 'הכתובת הזאת אינה פרופיל שולח בחשבון Maven Mails, ובחשבון עוד אין פרופילי שולח. הוסיפו פרופיל בדומיין ב-Maven Mails.'
            : 'הכתובת הזאת אינה פרופיל שולח בחשבון Maven Mails. הפרופילים בחשבון: ' . implode(', ', $known));
    }

    /** A profile as the sender field holds it: `Name <address>` (the address alone without a name). */
    public static function from_line(array $sender): string
    {
        $name = trim((string) ($sender['displayName'] ?? ''));

        return $name === '' ? (string) $sender['address'] : $name . ' <' . $sender['address'] . '>';
    }

    /**
     * The account's sender profiles for the saved key, or the reason they could not be read.
     *
     * @return array{senders: list<array<string, mixed>>, error: ?string}
     */
    public function senders(): array
    {
        $client = $this->connection();
        if ($client === null) {
            return ['senders' => [], 'error' => null];
        }
        try {
            return ['senders' => $client->listSenders(), 'error' => null];
        } catch (MailsApiException $error) {
            return ['senders' => [], 'error' => self::explain($error)];
        }
    }

    /** An API error in Hebrew, with what to do; the code stays for support. */
    public static function explain(MailsApiException $error): string
    {
        $text = match ($error->errorCode) {
            'invalid_api_key' => 'המפתח לא תקין או בוטל. צרו מפתח חדש ב-Maven Mails (מפתחות API) והדביקו אותו כאן.',
            'insufficient_scope' => 'למפתח אין הרשאה לפעולה הזאת. צרו מפתח עם הרשאות שליחה וקריאת פרופילים.',
            'domain_not_verified' => 'הדומיין של כתובת השולח עוד לא אומת ב-Maven Mails. אחרי שכל רשומות ה-DNS נמצאו, Amazon מאשר בדרך כלל תוך שעה.',
            'domain_not_allowed' => 'המפתח מוגבל לדומיינים אחרים. השתמשו במפתח שמותר לו הדומיין של כתובת השולח.',
            'sender_not_allowed', 'sender_not_found' => 'כתובת השולח אינה פרופיל שולח בחשבון. בחרו כתובת מהרשימה.',
            'organization_suspended' => 'החשבון ב-Maven Mails מושעה. פנו לצוות Maven.',
            'daily_quota_exceeded' => 'החשבון הגיע למכסה היומית. השליחה תחזור מחר, או פנו לצוות Maven.',
            'rate_limited' => 'יותר מדי שליחות בזמן קצר. נסו שוב בעוד דקה.',
            'network_error' => 'אין חיבור לשרת של Maven Mails. בדקו את כתובת ה-API, או נסו שוב בעוד רגע.',
            default => $error->getMessage(),
        };

        return sprintf('%s (%s)', $text, $error->errorCode);
    }

    /** @return array{ok: bool, message: string, to: string} on success the message is the new message id */
    public function send_test(string $to): array
    {
        if ($this->connection() === null) {
            return ['ok' => false, 'message' => 'התוסף עדיין לא מחובר. הדביקו מפתח API ולחצו "התחבר".', 'to' => $to];
        }
        $client = $this->client();
        if ($client === null) {
            return ['ok' => false, 'message' => 'עוד לא נבחרה כתובת שולח. בחרו אחת מהרשימה ושמרו.', 'to' => $to];
        }
        try {
            $result = $client->send([
                'to' => [$to],
                'subject' => 'Maven Mails - מייל בדיקה',
                'text' => 'אם קיבלת הודעה זו, החיבור ל-Maven Mails פועל.',
            ]);
        } catch (MailsApiException $error) {
            return ['ok' => false, 'message' => self::explain($error), 'to' => $to];
        }

        return ['ok' => true, 'message' => $result['id'], 'to' => $to];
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
        set_transient(self::NOTICE_TRANSIENT, $result['saved'] ? ['success', (string) ($result['message'] ?? 'ההגדרות נשמרו.')] : ['error', (string) $result['error']], 60);
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE_SLUG));
        exit;
    }

    /** The test mail goes to the address typed beside the button, else to the signed-in user. */
    public function handle_test(): void
    {
        check_ajax_referer('maven_mails_test');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'אין הרשאה.'], 403);
        }
        $to = sanitize_email(wp_unslash((string) ($_POST['to'] ?? '')));
        if ($to === '' || !is_email($to)) {
            $to = (string) wp_get_current_user()->user_email;
        }
        $result = $this->send_test($to);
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

    /**
     * The settings form. The stored API key is never printed: its field is always empty. Once a key is
     * saved the sender is a list of the account's profiles (the stored one stays selected, marked when it
     * is no longer among them); until then the screen says what to do first. The test mail goes to the
     * address beside its button, the signed-in user's by default.
     */
    public function render_form_fields(): void
    {
        $settings = $this->get();
        $hasKey = $settings['api_key'] !== '';
        $list = $hasKey ? $this->senders() : ['senders' => [], 'error' => null];
        if ($hasKey && $list['error'] !== null) {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html('לא הצלחנו לקרוא את פרופילי השולח מ-Maven Mails: ' . $list['error']));
        } elseif ($hasKey && $settings['from'] === '') {
            echo '<div class="notice notice-warning inline"><p>' . esc_html('התוסף מחובר, אבל עוד לא נבחרה כתובת שולח. עד שתבחרו, מיילים מהאתר לא יישלחו דרך Maven Mails.') . '</p></div>';
        }

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));
        echo '<input type="hidden" name="action" value="maven_mails_save">';
        wp_nonce_field('maven_mails_save');
        echo '<table class="form-table" role="presentation">';
        printf(
            '<tr><th><label for="mm_api_key">מפתח API</label></th><td><input id="mm_api_key" class="regular-text" type="password" dir="ltr" name="maven_mails[api_key]" value="" autocomplete="new-password" placeholder="%s"><p class="description">%s</p></td></tr>',
            esc_attr($hasKey ? 'שמור. השאר ריק כדי לא לשנות' : 'mmail_live_...'),
            esc_html($hasKey ? 'מפתח חדש מחליף את השמור.' : 'ב-Maven Mails: מפתחות API, יצירת מפתח. הדביקו אותו כאן ולחצו "התחבר".'),
        );

        echo '<tr><th><label for="mm_from">כתובת שולח</label></th><td>';
        if (!$hasKey) {
            echo '<p class="description">' . esc_html('אחרי החיבור תבחרו כאן כתובת שולח מתוך פרופילי השולח של החשבון.') . '</p>';
        } elseif ($list['error'] !== null) {
            // The list could not be read: keep the stored sender as it is.
            printf('<input type="hidden" name="maven_mails[from]" value="%s"><code dir="ltr">%s</code>', esc_attr($settings['from']), esc_html($settings['from'] ?: '—'));
        } elseif ($list['senders'] === []) {
            if ($settings['from'] !== '') {
                // The saved sender stays until there is a profile to replace it with.
                printf('<input type="hidden" name="maven_mails[from]" value="%s"><code dir="ltr">%s</code> ', esc_attr($settings['from']), esc_html($settings['from'] . ' (לא נמצא בחשבון)'));
            }
            echo '<p class="description">' . esc_html('בחשבון עוד אין פרופילי שולח. הוסיפו פרופיל ב-Maven Mails (דומיינים, הדומיין, פרופילי שולח) ורעננו את הדף.') . '</p>';
        } else {
            $current = $settings['from'] === '' ? null : self::address_of($settings['from']);
            echo '<select id="mm_from" name="maven_mails[from]" dir="ltr">';
            printf('<option value="">%s</option>', esc_html('בחרו כתובת שולח'));
            $found = false;
            foreach ($list['senders'] as $sender) {
                $line = self::from_line($sender);
                $selected = $current !== null && strtolower((string) $sender['address']) === $current;
                $found = $found || $selected;
                printf('<option value="%s"%s>%s</option>', esc_attr($line), $selected ? ' selected' : '', esc_html($line));
            }
            if ($current !== null && !$found) {
                printf('<option value="%s" selected>%s</option>', esc_attr($settings['from']), esc_html($settings['from'] . ' (לא נמצא בחשבון)'));
            }
            echo '</select><p class="description">' . esc_html('הכתובת שממנה יישלחו כל המיילים של האתר. השם שמופיע ליד הכתובת הוא שם התצוגה שהנמענים רואים.') . '</p>';
        }
        echo '</td></tr>';

        printf(
            '<tr><th><label for="mm_api_url">כתובת ה-API</label></th><td><input id="mm_api_url" class="regular-text" type="url" dir="ltr" name="maven_mails[api_url]" value="%s"><p class="description">%s</p></td></tr>',
            esc_attr($settings['api_url']),
            esc_html('בדרך כלל אין צורך לשנות.'),
        );
        echo '</table>';
        printf('<p><button type="submit" class="button button-primary">%s</button></p>', esc_html($hasKey ? 'שמור' : 'התחבר'));
        echo '</form>';

        if ($hasKey && $settings['from'] !== '') {
            $me = (string) wp_get_current_user()->user_email;
            echo '<h2>' . esc_html('מייל בדיקה') . '</h2>';
            printf(
                '<p><label for="mm_test_to">%s</label> <input id="mm_test_to" class="regular-text" type="email" dir="ltr" value="%s"> <button type="button" class="button" id="mm_test" data-nonce="%s" data-url="%s">%s</button></p><p id="mm_test_result" aria-live="polite"></p>',
                esc_html('שלח אל'),
                esc_attr($me),
                esc_attr(wp_create_nonce('maven_mails_test')),
                esc_url(admin_url('admin-ajax.php')),
                esc_html('שלח מייל בדיקה'),
            );
            echo <<<'HTML'
<script>
document.getElementById('mm_test').addEventListener('click', function (e) {
    var b = e.currentTarget, out = document.getElementById('mm_test_result'), to = document.getElementById('mm_test_to').value;
    out.textContent = 'שולח אל ' + to + '...';
    fetch(b.dataset.url, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams({action: 'maven_mails_test', _wpnonce: b.dataset.nonce, to: to})})
        .then(function (r) { return r.json(); })
        .then(function (r) {
            out.textContent = r.success
                ? 'נשלח אל ' + r.data.to + '. בדקו את תיבת הדואר, וגם את תיקיית הספאם. אפשר לראות אותו גם בלוג ב-Maven Mails (' + r.data.message + ').'
                : 'נכשל: ' + (r.data && r.data.message);
        })
        .catch(function () { out.textContent = 'נכשל: אין תשובה מהאתר. נסו שוב.'; });
});
</script>
HTML;
        }
    }

    /** The lower-cased address of "a@b.c" or "Name <a@b.c>", or null when it is not an address. */
    public static function address_of(string $from): ?string
    {
        $address = preg_match('/<([^<>]*)>\s*$/', $from, $match) === 1 ? trim($match[1]) : trim($from);

        return preg_match('/^[^@\s<>]+@[^@\s<>]+\.[^@\s<>]+$/', $address) === 1 ? strtolower($address) : null;
    }

    /**
     * The sender field as it is stored and sent: `Name <address>`, or the address alone. Also takes a
     * name and an address without angle brackets (`Shop noreply@shop.co.il`, the way people paste
     * them), on one line or two. Null when there is no address in it.
     */
    public static function normalize_from(string $from): ?string
    {
        $from = trim((string) preg_replace('/\s+/u', ' ', $from));
        if (preg_match('/^(.*?)\s*<([^<>]+)>\s*$/u', $from, $match) === 1) {
            $name = trim($match[1], " \t\"'");
            $address = trim($match[2]);
        } elseif (preg_match('/[^@\s<>"\',]+@[^@\s<>"\',]+\.[^@\s<>"\',]+/u', $from, $match) === 1) {
            $address = $match[0];
            $name = trim(str_replace($address, '', $from), " \t\"',");
        } else {
            return null;
        }
        if (preg_match('/^[^@\s<>]+@[^@\s<>]+\.[^@\s<>]+$/', $address) !== 1) {
            return null;
        }

        return $name === '' ? $address : $name . ' <' . $address . '>';
    }

    /** @return array{saved: false, error: string} */
    private static function rejected(string $error): array
    {
        return ['saved' => false, 'error' => $error];
    }
}
