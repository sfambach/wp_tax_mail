<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;

/**
 * Where FormatWarnings are seen: a section on the «Mail» tab with «Clear», and a notice on every Taxmod page while any
 * is open — a shop that changed its mails must not wait unnoticed in a folder.
 */
final class FormatWarningsScreen
{
    public const CLEAR = 'taxmail_warnings_clear';

    /** The section on the «Mail» tab; empty when nothing is flagged. */
    public static function section(): string
    {
        $warnings = FormatWarnings::all();

        if ($warnings === []) {
            return '';
        }

        $rows = [];

        foreach ($warnings as $warning) {
            $why = FormatWarnings::reasonText($warning['reason']) . ($warning['error'] !== '' ? ': ' . $warning['error'] : '');
            $rows[] = [esc_html($warning['date']), esc_html($warning['sender']), esc_html($warning['subject']), esc_html($why), esc_html($warning['folder'])];
        }

        return '<details open id="taxmail-warnings"><summary>' . esc_html__('Mails no reader understood', 'taxmail') . '</summary><p>'
            . esc_html__('These mails look like orders, but no reader read them, or a reader failed or found nothing in them. Usually a shop changed its mails or is new: a reader has to be written or fixed. The mails lie in the folder named.', 'taxmail')
            . '</p>' . Table::plain([[__('Date', 'taxmail')], [__('Sender', 'taxmail')], [__('Subject', 'taxmail')], [__('Why', 'taxmail')], [__('Folder', 'taxmail')]], $rows)
            . '<p>' . ListPage::button(__('Clear the list', 'taxmail'), wp_nonce_url(admin_url('admin-post.php?action=' . self::CLEAR), self::CLEAR)) . '</p></details>';
    }

    /** A notice on the Taxmod pages while warnings are open; the tab itself shows the list instead. */
    public static function notice(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $count = count(FormatWarnings::all());

        if ($count === 0 || ! str_starts_with($page, 'taxmod') || ! current_user_can(Plugin::CAPABILITY)) {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>Taxmod Mail:</strong> '
            /* translators: %d: number of mails */
            . esc_html(sprintf(_n('%d mail looks like an order, but no reader understood it.', '%d mails look like orders, but no reader understood them.', $count, 'taxmail'), $count))
            . ' <a href="' . esc_url(Plugin::tabUrl() . '#taxmail-warnings') . '">' . esc_html__('Show', 'taxmail') . '</a></p></div>';
    }

    /**
     * The tile on the logistics cockpit while warnings are open (filter taxmod_logistics_due_tiles of the Lager).
     *
     * @param mixed $tiles the tiles other modules added
     * @return list<mixed>
     */
    public static function tile(mixed $tiles): array
    {
        $tiles = is_array($tiles) ? array_values($tiles) : [];
        $count = count(FormatWarnings::all());

        if ($count === 0 || ! current_user_can(Plugin::CAPABILITY)) {
            return $tiles;
        }

        $tiles[] = [__('Mails no reader understood', 'taxmail'), $count, Plugin::tabUrl() . '#taxmail-warnings',
            [__('A shop changed its mails or is new.', 'taxmail')], true];

        return $tiles;
    }
}
