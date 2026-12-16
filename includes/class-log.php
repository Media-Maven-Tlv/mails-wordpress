<?php
/**
 * Failure log (kept locally) and the "recent messages" admin page (read from the Maven Mails API).
 */

if (!defined('ABSPATH')) {
    exit;
}

use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;

final class Maven_Mails_Log
{
    public const OPTION = 'maven_mails_failures';
    public const MAX_ENTRIES = 50;
    public const PAGE_SLUG = 'maven-mails-log';

    /** @var callable(): ?MailsClient */
    private $clientProvider;

    /** @param callable(): ?MailsClient $clientProvider */
    public function __construct(callable $clientProvider)
    {
        $this->clientProvider = $clientProvider;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'add_menu']);
    }

    public function add_menu(): void
    {
        add_submenu_page('options-general.php', 'Maven Mails - יומן', 'Maven Mails - יומן', 'manage_options', self::PAGE_SLUG, [$this, 'render_page']);
    }

    /**
     * Records a send that did not leave the site, newest kept, oldest dropped.
     * Never stores message bodies or attachments: reason, subject, first recipient and the API's error details only.
     *
     * @param array<string, mixed> $context subject, to, message, errorCode, httpStatus, requestId
     */
    public function record(string $reason, array $context = []): void
    {
        $entries = $this->entries();
        $entries[] = ['time' => gmdate('c'), 'reason' => $reason] + $context;
        update_option(self::OPTION, array_slice($entries, -self::MAX_ENTRIES), false);
    }

    /** @return list<array<string, mixed>> newest first */
    public function recent(): array
    {
        return array_reverse($this->entries());
    }

    /** @return list<array<string, mixed>> oldest first */
    private function entries(): array
    {
        $stored = get_option(self::OPTION, []);

        return is_array($stored) ? array_values($stored) : [];
    }

    public function render_page(): void
    {
        echo '<div class="wrap" dir="rtl"><h1>Maven Mails - יומן</h1>';
        $this->render_failures();
        $this->render_messages();
        echo '</div>';
    }

    private function render_failures(): void
    {
        echo '<h2>שליחות שנכשלו באתר</h2>';
        $failures = $this->recent();
        if ($failures === []) {
            echo '<p>אין כישלונות.</p>';

            return;
        }
        echo '<table class="widefat striped"><thead><tr><th>זמן</th><th>סיבה</th><th>קוד שגיאה</th><th>נושא</th><th>נמען</th><th>פרטים</th></tr></thead><tbody>';
        foreach ($failures as $entry) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html((string) ($entry['time'] ?? '')),
                esc_html((string) ($entry['reason'] ?? '')),
                esc_html((string) ($entry['errorCode'] ?? '')),
                esc_html((string) ($entry['subject'] ?? '')),
                esc_html((string) ($entry['to'] ?? '')),
                esc_html((string) ($entry['message'] ?? '')),
            );
        }
        echo '</tbody></table>';
    }

    private function render_messages(): void
    {
        echo '<h2>100 ההודעות האחרונות</h2>';
        $client = ($this->clientProvider)();
        if ($client === null) {
            echo '<p>יש להגדיר את התוסף תחת הגדרות &larr; Maven Mails.</p>';

            return;
        }
        try {
            $page = $client->listMessages(['limit' => 100]);
        } catch (MailsApiException $error) {
            printf('<p>טעינת ההודעות נכשלה: %s</p>', esc_html($error->errorCode . ' - ' . $error->getMessage()));

            return;
        }
        if ($page['data'] === []) {
            echo '<p>אין הודעות.</p>';

            return;
        }
        echo '<table class="widefat striped"><thead><tr><th>נושא</th><th>נמען</th><th>סטטוס</th><th>זמן</th></tr></thead><tbody>';
        foreach ($page['data'] as $message) {
            $to = $message['to'] ?? [];
            $first = is_array($to) ? (string) ($to[0] ?? '') : (string) $to;
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html((string) ($message['subject'] ?? '')),
                esc_html($first),
                esc_html((string) ($message['status'] ?? '')),
                esc_html((string) ($message['createdAt'] ?? '')),
            );
        }
        echo '</tbody></table>';
    }
}
