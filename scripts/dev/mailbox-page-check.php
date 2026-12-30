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

// Stefan 30.12.2026 (card «Postfach so umbauen wie im Bild»): the folders as a process with counts, the rules' folders beside it.
$plan = new \TaxMail\Core\Mailbox\FolderPlan();
$bar  = MailboxPage::bar(['INBOX', 'Taxmod/Importiert', 'Taxmod/Verworfen', 'Taxmod/Nicht erkannt', 'Taxmod/Versand'],
    ['INBOX' => 13, 'Taxmod/Importiert' => 418, 'Taxmod/Verworfen' => 57, 'Taxmod/Nicht erkannt' => 2, 'Taxmod/Versand' => 4], 'Taxmod/Nicht erkannt', $plan);
$pos  = static fn (string $what): int => (int) strpos($bar, $what);
$pruefe(str_contains($bar, 'class="taxmod-steps"') && $pos('>' . esc_html__('Inbox', 'taxmail') . '<') < $pos('>' . esc_html__('Not recognised', 'taxmail') . '<')
    && $pos('>' . esc_html__('Not recognised', 'taxmail') . '<') < $pos('taxmod-steps-ends'), 'Stefan 30.12.: the bar reads Posteingang → Nicht erkannt → Importiert | Verworfen');
$pruefe(str_contains($bar, 'is-active" href="' . esc_url(MailboxPage::url(['ordner' => 'Taxmod/Nicht erkannt'])) . '" aria-current="step"><span class="taxmod-step-label">' . esc_html__('Not recognised', 'taxmail') . '</span><span class="taxmod-step-count">2</span>')
    && str_contains($bar, '<span class="taxmod-step-count">418</span>') && str_contains($bar, '<span class="taxmod-step-count">57</span>'), 'every folder carries its count, the open one is marked and links to itself');
$pruefe(str_contains($bar, 'taxmod-steps-beside') && str_contains($bar, '>Versand <span class="count">(4)</span>'), 'a sorting rule\'s own folder stands beside the process, by its last name, with its count');
$pruefe(str_contains($bar, esc_html__('Inbox: not read yet · Not recognised: no reader fits, it needs you · Imported and Discarded: done.', 'taxmail')), 'a line says what each folder means');

$haken = static fn (mixed $p): array => [...(is_array($p) ? $p : []), new class implements \Taxmod\Core\Import\Mail\OrderMailParser {
    public function key(): string { return 'check'; }
    public function shopName(): string { return 'Checkshop'; }
    public function recognises(\Taxmod\Core\Import\Mail\MailMessage $mail): bool { return $mail->senderDomain() === 'check.example'; }
    public function parse(\Taxmod\Core\Import\Mail\MailMessage $mail): \Taxmod\Core\Import\OrderProposal { throw new \RuntimeException('not here'); }
    public function kinds(): array { return []; }
    public function version(): string { return '1'; }
}];
add_filter('taxmail_parsers', $haken);
$pruefe(MailboxPage::reader(['address' => 'orders@check.example', 'subject' => 'x']) === 'Checkshop' && MailboxPage::reader(['address' => 'a@nobody.example', 'subject' => 'x']) === '',
    'the column «Leser» names the reader that knows the sender, none where none does');
remove_filter('taxmail_parsers', $haken);
$gehoert = MailboxPage::belongsTo([['platform' => 'AliExpress', 'number' => '8123', 'status' => 'open'], ['platform' => 'Mouser', 'number' => '2614', 'status' => 'imported']]);
$pruefe(str_contains($gehoert, 'AliExpress 8123') && str_contains($gehoert, esc_html__('open in the inbox', 'taxmail')) && str_contains($gehoert, esc_html__('taken', 'taxmail')) && MailboxPage::belongsTo([]) === '—',
    'the column «Gehört zu» names each order read from the mail and how far it got, a dash where none');
$pruefe(has_action('admin_post_' . MailboxPage::DISCARD) !== false && has_action('admin_post_' . MailboxPage::READ) !== false, 'the acts «Verwerfen» and «Jetzt lesen» are registered');
$pruefe(\TaxMail\WordPress\MailOrders::of([]) === [] && is_array(\TaxMail\WordPress\MailOrders::of(['<nobody@check.example>'])), 'the lookup of a mail\'s orders reads the modeller\'s inbox without failing');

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
