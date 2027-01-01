<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use TaxMail\Core\Imap\ImapException;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\Admin\Table;

/**
 * Stefan 30.12.2026 (card «Postfach so umbauen wie im Bild», «Ja, wie im Bild»): the folders as a process bar with a count each —
 * Posteingang (not read yet) → Nicht erkannt (no reader fits, needs him) → Importiert | Verworfen (done) — the rules' own folders
 * beside it; per mail the reader that knows its sender and the orders the inbox read from it («Gehört zu»), «Jetzt lesen»,
 * «Verwerfen», «Händler zuordnen» (a sorting rule for its sender) and «.eml»; a search the server runs in the open folder.
 *
 * ```mermaid
 * flowchart LR
 *   P["Posteingang"] --> N["Nicht erkannt"] --> E["Importiert | Verworfen"]
 * ```
 *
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

    public const DISCARD = 'taxmail_mailbox_discard';

    public const READ = 'taxmail_mailbox_read';

    /** The settings page's parameter that adds a rule line for a sender to the sorting rules (not saved until he saves). */
    public const RULE = 'regel';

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

        $uid = absint($_GET['uid'] ?? 0);

        // Stefan 01.01.2027 («Jetzt für die Detailansicht»): a mail's own page.
        if ($uid > 0 && Settings::credentials() !== null) {
            return (new MailDetail())->render(sanitize_text_field(wp_unslash((string) ($_GET['ordner'] ?? ''))), $uid, $version);
        }

        $content = $this->content();

        return Screen::list(__('Purchasing', 'taxmail') . ' – ' . __('Mailbox', 'taxmail'), [['html' => $content]], $this->views, $version, __('Logistics', 'taxmail'));
    }

    private function content(): string
    {
        if (Settings::credentials() === null) {
            return '<p>' . esc_html__('No mailbox is configured yet.', 'taxmail') . ' ' . ListPage::button(__('To the mail settings', 'taxmail'), Plugin::tabUrl()) . '</p>';
        }

        $settings = Settings::load();
        $plan     = $settings->folders;
        $search   = sanitize_text_field(wp_unslash((string) ($_GET['suche'] ?? '')));

        try {
            $read = (new MailSource($settings))->overview(sanitize_text_field(wp_unslash((string) ($_GET['ordner'] ?? ''))), self::SHOWN, $search);
        } catch (ImapException $e) {
            return '<div class="notice notice-error"><p>' . esc_html(sprintf(__('The mailbox could not be read: %s', 'taxmail'), $e->getMessage())) . '</p></div>';
        }

        $folder = $read['folder'];
        $open   = in_array($folder, [$plan->inbox, $plan->unrecognised], true);
        $form   = 'taxmail-mailbox';
        $orders = MailOrders::of(array_column($read['mails'], 'message_id'));
        $rows   = [];

        foreach ($read['mails'] as $uid => $mail) {
            $reader = self::reader($mail);
            $rows[] = [
                ListPage::field(\Taxmod\Core\Description\InputKind::Tick, 'selected[]', (string) $uid, ['form' => $form, 'label' => __('Select', 'taxmail')]),
                esc_html($mail['date']),
                esc_html($mail['sender']),
                \Taxmod\WordPress\Admin\Link::to(MailDetail::url($folder, $uid), $mail['subject'] === '' ? __('(no subject)', 'taxmail') : $mail['subject']),
                $reader === '' ? '<span class="taxmod-error">' . esc_html__('none', 'taxmail') . '</span>' : esc_html($reader),
                self::belongsTo($orders[$mail['message_id']] ?? []),
                self::actions($folder, $uid, $mail, $reader, isset($orders[$mail['message_id']])),
            ];
        }

        $columns = [[__('Select all', 'taxmail')], [__('Date', 'taxmail')], [__('Sender', 'taxmail')], [__('Subject', 'taxmail')], [__('Reader', 'taxmail')], [__('Belongs to', 'taxmail')], [__('Actions', 'taxmail')]];
        /* translators: 1: shown mails, 2: mails in the folder */
        $count   = sprintf(__('%1$d of %2$d mails', 'taxmail'), count($rows), $read['counts'][$folder] ?? 0);
        $find    = ListPage::searchBox('taxmail-mailbox-search', $search, __('Sender, subject, number …', 'taxmail'), ['page' => 'taxmod-lager-modul', 'module' => self::SLUG, 'ordner' => $folder]);
        $bar     = Bar::bulk($form, $open ? self::DISCARD : self::MOVE, $open ? [self::DISCARD => __('Discard', 'taxmail')] : [self::MOVE => __('Back to inbox', 'taxmail')], $count, '', false, [], $find)
            . '<input type="hidden" form="' . esc_attr($form) . '" name="ordner" value="' . esc_attr($folder) . '">';

        $this->views = self::bar($read['folders'], $read['counts'], $folder, $plan);

        return $this->notice() . $bar . Table::plain($columns, $rows, $search === '' ? __('No mails in this folder.', 'taxmail') : __('No mail in this folder contains that.', 'taxmail'), 'taxmod-ticks');
    }

    /**
     * The folders as a process: Posteingang → Nicht erkannt → Importiert | Verworfen, each with its count; the sorting rules' own
     * folders beside it as tabs. A line below says what each folder means.
     *
     * @param list<string> $folders
     * @param array<string, int> $counts
     */
    public static function bar(array $folders, array $counts, string $open, \TaxMail\Core\Mailbox\FolderPlan $plan): string
    {
        $step  = static fn (string $name, string $label): array => [$name, $label, (int) ($counts[$name] ?? 0)];
        $steps = [$step($plan->inbox, __('Inbox', 'taxmail')), $step($plan->unrecognised, __('Not recognised', 'taxmail')),
            [$step($plan->imported, __('Imported', 'taxmail')), $step($plan->discarded, __('Discarded', 'taxmail'))]];
        $own   = array_values(array_diff($folders, [$plan->inbox, ...$plan->targets()]));
        $url   = static fn (string $name): string => self::url(['ordner' => $name]);

        return StatusBar::process($steps, $open, $url, array_map(static fn (string $name): array => $step($name, (string) preg_replace('~^.*/~', '', $name)), $own))
            . '<p class="description">' . esc_html__('Inbox: not read yet · Not recognised: no reader fits, it needs you · Imported and Discarded: done.', 'taxmail') . '</p>';
    }

    /**
     * The shop reader that knows the mail's sender — as the fetch asks it, from sender and subject; '' when none does.
     *
     * @param array{address: string, subject: string} $mail
     */
    public static function reader(array $mail): string
    {
        $parser = Plugin::registry()->parserFor(new \Taxmod\Core\Import\Mail\MailMessage(0, $mail['address'], $mail['subject'], null, '', ''));

        return $parser === null ? '' : $parser->shopName();
    }

    /**
     * «Gehört zu»: the orders the inbox read from the mail, each found through the head's search, and how far it got.
     *
     * @param list<array{platform: string, number: string, status: string}> $orders
     */
    public static function belongsTo(array $orders): string
    {
        if ($orders === []) {
            return '—';
        }

        $find  = (string) apply_filters('taxmod_head_scan_url', '');
        $state = static fn (string $status): string => match ($status) {
            'open'      => __('open in the inbox', 'taxmail'),
            'imported'  => __('taken', 'taxmail'),
            'discarded' => __('discarded', 'taxmail'),
            default     => $status,
        };

        return implode('<br>', array_map(static function (array $order) use ($find, $state): string {
            $label = trim($order['platform'] . ' ' . $order['number']);
            $link  = $find !== '' && $order['number'] !== '' ? \Taxmod\WordPress\Admin\Link::to(add_query_arg(\Taxmod\WordPress\Admin\HeadScan::FIELD, rawurlencode($order['number']), $find), $label) : esc_html($label);

            return $link . ' · ' . esc_html($state($order['status']));
        }, $orders));
    }

    /**
     * The row's buttons: «Ansehen» (the mail's own page, Stefan 01.01.2027); in the inbox «Jetzt lesen» (while the inbox has nothing from it) and «Verwerfen»; in «Nicht erkannt»
     * «Händler zuordnen» and «Verwerfen»; everywhere «.eml». Moving back to the inbox is the bulk action of the done folders.
     *
     * @param array{address: string} $mail
     */
    private static function actions(string $folder, int $uid, array $mail, string $reader, bool $filed): string
    {
        $plan    = Settings::load()->folders;
        $buttons = [ListPage::iconButton('visibility', __('View', 'taxmail'), MailDetail::url($folder, $uid))];

        if ($folder === $plan->inbox && $reader !== '' && ! $filed) {
            $buttons[] = self::rowButton(self::READ, $folder, $uid, 'update', __('Read now', 'taxmail'));
        }

        if ($folder === $plan->unrecognised) {
            $buttons[] = ListPage::iconButton('admin-users', __('Assign to a dealer', 'taxmail'), add_query_arg(self::RULE, rawurlencode($mail['address']), Plugin::tabUrl()) . '#taxmail-rules');
        }

        if (in_array($folder, [$plan->inbox, $plan->unrecognised], true)) {
            $buttons[] = self::rowButton(self::DISCARD, $folder, $uid, 'dismiss', __('Discard', 'taxmail'));
        }

        $buttons[] = ListPage::iconButton('download', __('.eml', 'taxmail'), wp_nonce_url(add_query_arg(['action' => self::EML, 'ordner' => $folder, 'uid' => $uid], admin_url('admin-post.php')), self::EML));

        return implode('', $buttons);
    }

    private static function rowButton(string $action, string $folder, int $uid, string $icon, string $label): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr($action) . '"><input type="hidden" name="ordner" value="' . esc_attr($folder) . '">'
            . '<input type="hidden" name="selected[]" value="' . esc_attr((string) $uid) . '">' . wp_nonce_field($action, '_wpnonce', true, false)
            . ListPage::iconButton($icon, $label) . '</form>';
    }

    private function notice(): string
    {
        // Stefan 01.01.2027 («An Bestellung hängen»): the papers now hang on the order, the mail is done.
        if (isset($_GET['angehaengt'])) {
            $order = sanitize_text_field(wp_unslash((string) ($_GET['bestellung'] ?? '')));
            $find  = (string) apply_filters('taxmod_head_scan_url', '');
            $link  = $find === '' ? esc_html($order) : \Taxmod\WordPress\Admin\Link::to(add_query_arg(\Taxmod\WordPress\Admin\HeadScan::FIELD, rawurlencode((string) preg_replace('~^.*\s~', '', $order)), $find), $order);

            /* translators: 1: number of papers, 2: order (link) */
            return '<div class="notice notice-success"><p>' . sprintf(esc_html(_n('%1$d paper attached to order %2$s, the mail is in «Imported».', '%1$d papers attached to order %2$s, the mail is in «Imported».', absint($_GET['angehaengt']), 'taxmail')), absint($_GET['angehaengt']), $link) . '</p></div>';
        }

        $moved = isset($_GET['verschoben']) ? absint($_GET['verschoben']) : null;
        $read  = isset($_GET['gelesen']) ? absint($_GET['gelesen']) : null;

        if ($read !== null) {
            return '<div class="notice notice-success"><p>' . esc_html($read === 0 ? __('Read: nothing new for the inbox (already there or no order).', 'taxmail')
                /* translators: %d: number of proposals */
                : sprintf(_n('Read: %d proposal is in the inbox now.', 'Read: %d proposals are in the inbox now.', $read, 'taxmail'), $read)) . '</p></div>';
        }

        return $moved === null ? '' : '<div class="notice notice-success"><p>'
            /* translators: %d: number of mails */
            . esc_html(sprintf(_n('%d mail moved.', '%d mails moved.', $moved, 'taxmail'), $moved)) . '</p></div>';
    }

    /** admin-post: the ticked mails back into the inbox; back to the folder they came from. */
    public static function handleMove(): string
    {
        [$folder, $uids, $source] = self::ticked(self::MOVE);

        if ($folder === Settings::load()->folders->inbox) {
            ListPage::fail(__('Nothing ticked, nothing moved.', 'taxmail'), self::url(['ordner' => $folder]));
        }

        return self::url(['ordner' => $folder, 'verschoben' => $source->moveToInbox($folder, $uids)]);
    }

    /** admin-post (Stefan 30.12.2026): the ticked mails of the inbox or «Nicht erkannt» into «Verworfen»; nothing is deleted. */
    public static function handleDiscard(): string
    {
        [$folder, $uids, $source] = self::ticked(self::DISCARD);
        $plan = Settings::load()->folders;

        if (! in_array($folder, [$plan->inbox, $plan->unrecognised], true)) {
            ListPage::fail(__('Nothing ticked, nothing moved.', 'taxmail'), self::url(['ordner' => $folder]));
        }

        return self::url(['ordner' => $folder, 'verschoben' => $source->discard($folder, $uids)]);
    }

    /** admin-post (Stefan 30.12.2026 «Jetzt lesen»): one mail of the inbox read now; its proposals go to the modeller's inbox. */
    public static function handleRead(): string
    {
        [$folder, $uids, $source] = self::ticked(self::READ);

        if ($folder !== Settings::load()->folders->inbox || ! class_exists(\Taxmod\WordPress\Import\Inbox::class)) {
            ListPage::fail(__('Only mails of the inbox are read.', 'taxmail'), self::url(['ordner' => $folder]));
        }

        $filed = (new \Taxmod\WordPress\Import\Inbox())->search(new OneMail($source), (string) $uids[0]);

        return self::url(['ordner' => $folder, 'gelesen' => $filed]);
    }

    /**
     * The right, the nonce, the folder and the ticked UIDs of a posted act.
     *
     * @return array{0: string, 1: non-empty-list<int>, 2: MailSource}
     */
    private static function ticked(string $action): array
    {
        if (! current_user_can(self::RIGHT)) {
            ListPage::fail(__('No permission.', 'taxmail'), self::url());
        }

        ListPage::nonce($action);

        $folder = sanitize_text_field(wp_unslash((string) ($_POST['ordner'] ?? '')));
        $uids   = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
        $source = new MailSource(Settings::load());

        if ($uids === [] || ! in_array($folder, $source->shownFolders(), true)) {
            ListPage::fail(__('Nothing ticked, nothing moved.', 'taxmail'), self::url(['ordner' => $folder]));
        }

        return [$folder, $uids, $source];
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
