<?php declare(strict_types=1);
/**
 * Stage 2.0 item 50 at the boundary: the mailbox page stands in the logistics under «Einkauf» with the purchase's right,
 * says so without a configured mailbox, and its two acts are registered.
 *
 *     php scripts/dev/mailbox-page-check.php [path/to/wordpress]
 *
 * Reads only. The IMAP side (folders, .eml, move) is covered by tests/Core/Imap; a real mailbox is not needed here.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use TaxMail\WordPress\MailboxPage;
use Taxmod\WordPress\Admin\StatusBar;
use TaxMail\WordPress\Settings;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$pages = array_values(array_filter((array) apply_filters('taxmod_logistics_pages', []), static fn (mixed $p): bool => is_array($p) && ($p['slug'] ?? '') === MailboxPage::SLUG));
$pruefe(count($pages) === 1, 'the mailbox is one page of the logistics');
$pruefe(($pages[0]['area'] ?? '') === 'purchasing' && ($pages[0]['capability'] ?? '') === MailboxPage::RIGHT, 'under «Einkauf», with the purchase right');
$pruefe(has_action('admin_post_' . MailboxPage::MOVE) !== false && has_action('admin_post_' . MailboxPage::EML) !== false, 'its acts «Back to inbox» and «.eml» are registered');

$tabs = StatusBar::views(MailboxPage::tabs(['INBOX', 'Bestellt', 'Erledigt'], 'INBOX', 'Bestellt', 13), 'Bestellt', static fn (string $n): string => 'https://example.test/?ordner=' . $n);
// Stefan 30.12.2026: the tabs read «o (0)», «a (0)» — one letter of the folder name each.
$pruefe(str_contains($tabs, '?ordner=Bestellt">Bestellt <span class="count">(13)</span>') && str_contains($tabs, '?ordner=INBOX">' . esc_html__('Inbox', 'taxmail') . '</a>') && str_contains($tabs, '>Erledigt</a>'), 'the folder tabs carry the whole folder name, link to their folder, the open one with its count');

if (Settings::credentials() === null) {
    $html = (new MailboxPage())->render();
    $pruefe(str_contains($html, Plugin_tab_hint()), 'without a mailbox it says so and leads to the mail settings');
} else {
    echo "  --   a mailbox is configured: the page reads it (not run here)\n";
}

function Plugin_tab_hint(): string
{
    return esc_url(\TaxMail\WordPress\Plugin::tabUrl());
}

wp_set_current_user(0);
$pruefe(! current_user_can(MailboxPage::RIGHT), 'a user without the purchase right does not get it');

echo $bad === 0 ? "mailbox-page-check: green\n" : "mailbox-page-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
