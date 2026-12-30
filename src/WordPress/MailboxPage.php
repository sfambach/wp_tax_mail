<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use TaxMail\Core\Imap\ImapException;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\Admin\Table;

/**
 * Stage 2.0 item 50 (provisional; Stefan 18.12. «Einkaufspostfach in Logistik anzeigen … Mails je Ordner sehen,
 * zurückverschieben» and «Mail als Datei herunterladen (.eml)»): the purchasing mailbox as a logistics page under «Einkauf».
 * One view per folder (inbox, the import's folders, the sorting rules' folders); per mail «.eml» and, outside the inbox,
 * «Back to inbox», which the next fetch then reads again. Headers only are read for the list: nothing is marked read.
 */
final class MailboxPage
{
    public const SLUG = 'taxmod-postfach';

    public const MOVE = 'taxmail_mailbox_move';

    public const EML = 'taxmail_mailbox_eml';

    /** The right of the purchasing (the stock module's StockRights::PURCHASE): the mails are the purchase's papers. */
    public const RIGHT = 'taxmod_purchase';

    /** The newest mails a folder shows; older ones stay on the server. */
    private const SHOWN = 100;

    /** @param array<string, string|int> $args */
    public static function url(array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::SLUG, ...$args], admin_url('admin.php'));
    }

    /**
     * The page's entry for the logistics navigation (filter taxmod_logistics_pages of the stock module).
     *
     * @return array<string, mixed>
     */
    public static function entry(): array
    {
        return [
            'slug'       => self::SLUG,
            'label'      => __('Mailbox', 'taxmail'),
            'area'       => 'purchasing',
            'capability' => self::RIGHT,
            'render'     => static fn (): string => (new self())->render(),
        ];
    }

    /** The folders as the views of the page's status bar, set while the content is drawn. */
    private string $views = '';

    public function render(): string
    {
        $version = (string) (get_file_data(dirname(__DIR__, 2) . '/wp-tax-mail.php', ['version' => 'Version'])['version'] ?? '');

        $content = $this->content();

        return Screen::list(__('Purchasing', 'taxmail') . ' – ' . __('Mailbox', 'taxmail'), [['html' => $content]], $this->views, $version, __('Logistics', 'taxmail'));
    }

    private function content(): string
    {
        if (Settings::credentials() === null) {
            return '<p>' . esc_html__('No mailbox is configured yet.', 'taxmail') . ' ' . ListPage::button(__('To the mail settings', 'taxmail'), Plugin::tabUrl()) . '</p>';
        }

        $source = new MailSource(Settings::load());

        try {
            $folders = $source->shownFolders();
            $inbox   = Settings::load()->folders->inbox;
            $asked   = sanitize_text_field(wp_unslash((string) ($_GET['ordner'] ?? '')));
            $folder  = in_array($asked, $folders, true) ? $asked : $inbox;
            $read    = $source->folderMails($folder, self::SHOWN);
        } catch (ImapException $e) {
            return '<div class="notice notice-error"><p>' . esc_html(sprintf(__('The mailbox could not be read: %s', 'taxmail'), $e->getMessage())) . '</p></div>';
        }

        $form  = 'taxmail-mailbox';
        $back  = $folder !== $inbox;
        $rows  = [];

        foreach ($read['mails'] as $uid => $mail) {
            $eml    = wp_nonce_url(add_query_arg(['action' => self::EML, 'ordner' => $folder, 'uid' => $uid], admin_url('admin-post.php')), self::EML);
            $rows[] = [
                $back ? ListPage::field(\Taxmod\Core\Description\InputKind::Tick, 'selected[]', (string) $uid, ['form' => $form, 'label' => __('Select', 'taxmail')]) : '',
                esc_html($mail['date']),
                esc_html($mail['sender']),
                esc_html($mail['subject']),
                ListPage::button(__('.eml', 'taxmail'), $eml),
            ];
        }

        $columns = [[__('Select all', 'taxmail')], [__('Date', 'taxmail')], [__('Sender', 'taxmail')], [__('Subject', 'taxmail')], [__('File', 'taxmail')]];
        $rows    = $back ? $rows : array_map(static fn (array $row): array => array_slice($row, 1), $rows);
        $columns = $back ? $columns : array_slice($columns, 1);
        /* translators: 1: shown mails, 2: mails in the folder */
        $count   = sprintf(__('%1$d of %2$d mails', 'taxmail'), count($rows), $read['count']);
        $bar     = $back ? Bar::bulk($form, self::MOVE, [self::MOVE => __('Back to inbox', 'taxmail')], $count, '', false)
                . '<input type="hidden" form="' . esc_attr($form) . '" name="ordner" value="' . esc_attr($folder) . '">'
            : '<p class="description">' . esc_html($count) . '</p>';

        $this->views = StatusBar::views(self::tabs($folders, $inbox, $folder, (int) $read['count']), $folder, static fn (string $name): string => self::url(['ordner' => $name]));

        return $this->notice() . $bar . Table::plain($columns, $rows, __('No mails in this folder.', 'taxmail'), $back ? 'taxmod-ticks' : '');
    }

    /**
     * The folders as tabs for StatusBar::views: a list of [slug, label, count], the open folder with its count.
     * Stefan 30.12.2026 (screenshot, tabs «o (0)», «a (0)»): given name => label, views read one letter of each string as slug,
     * label and count, so every tab said one letter and linked nowhere.
     *
     * @param list<string> $folders
     * @return list<array{0: string, 1: string, 2?: int}>
     */
    public static function tabs(array $folders, string $inbox, string $open, int $count): array
    {
        return array_map(static fn (string $name): array => [$name, $name === $inbox ? __('Inbox', 'taxmail') : $name] + ($name === $open ? [2 => $count] : []), array_values($folders));
    }

    private function notice(): string
    {
        $moved = isset($_GET['verschoben']) ? absint($_GET['verschoben']) : null;

        return $moved === null ? '' : '<div class="notice notice-success"><p>'
            /* translators: %d: number of mails */
            . esc_html(sprintf(_n('%d mail moved back to the inbox.', '%d mails moved back to the inbox.', $moved, 'taxmail'), $moved)) . '</p></div>';
    }

    /** admin-post: the ticked mails back into the inbox; back to the folder they came from. */
    public static function handleMove(): string
    {
        if (! current_user_can(self::RIGHT)) {
            ListPage::fail(__('No permission.', 'taxmail'), self::url());
        }

        ListPage::nonce(self::MOVE);

        $folder = sanitize_text_field(wp_unslash((string) ($_POST['ordner'] ?? '')));
        $uids   = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
        $source = new MailSource(Settings::load());

        if ($uids === [] || ! in_array($folder, $source->shownFolders(), true) || $folder === Settings::load()->folders->inbox) {
            ListPage::fail(__('Nothing ticked, nothing moved.', 'taxmail'), self::url(['ordner' => $folder]));
        }

        return self::url(['ordner' => $folder, 'verschoben' => $source->moveToInbox($folder, $uids)]);
    }

    /** admin-post: one mail as an .eml file, as it lies on the server. */
    public static function handleEml(): void
    {
        if (! current_user_can(self::RIGHT)) {
            ListPage::fail(__('No permission.', 'taxmail'), self::url());
        }

        ListPage::nonce(self::EML);

        $folder = sanitize_text_field(wp_unslash((string) ($_GET['ordner'] ?? '')));
        $uid    = absint($_GET['uid'] ?? 0);
        $source = new MailSource(Settings::load());

        try {
            if ($uid === 0 || ! in_array($folder, $source->shownFolders(), true)) {
                ListPage::fail(__('This mail does not exist.', 'taxmail'), self::url());
            }

            $raw = $source->rawMail($folder, $uid);
        } catch (ImapException $e) {
            ListPage::fail(sprintf(__('The mailbox could not be read: %s', 'taxmail'), $e->getMessage()), self::url(['ordner' => $folder]));
        }

        nocache_headers();
        header('Content-Type: message/rfc822');
        header('Content-Disposition: attachment; filename="mail-' . $uid . '.eml"');
        header('Content-Length: ' . strlen($raw));
        // The file as the server keeps it — no markup, so nothing to escape.
        echo $raw; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
}
