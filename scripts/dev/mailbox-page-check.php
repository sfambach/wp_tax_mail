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

// Stefan 01.01.2027 («Jetzt für die Detailansicht»): one mail's page — head, acts, views; the stranger's HTML only in a closed frame.
$raw = "From: Shop <orders@shop.example>\r\nTo: einkauf@fambach.net\r\nSubject: =?UTF-8?Q?Bestellbest=C3=A4tigung?= 4711\r\nDate: Fri, 01 Jan 2027 10:00:00 +0100\r\n"
    . "Message-ID: <check-detail@shop.example>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
    . "--b1\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p onclick=\"steal()\">Danke</p><script>steal()</script><img src=\"https://track.example/p.gif\">\r\n"
    . "--b1\r\nContent-Type: application/pdf; name=\"rechnung.pdf\"\r\nContent-Disposition: attachment; filename=\"rechnung.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode('%PDF-1.4 check') . "\r\n--b1--\r\n";
$detail = (new \TaxMail\WordPress\MailDetail())->page('Taxmod/Nicht erkannt', 42, $raw, '0', [40, 42, 45]);
$frame  = preg_match('~<iframe[^>]*sandbox="allow-popups allow-popups-to-escape-sandbox"[^>]*srcdoc="([^"]*)"~', $detail, $m) === 1 ? html_entity_decode($m[1]) : '';
$pruefe(str_contains($detail, 'Bestellbestätigung 4711') && str_contains($detail, 'taxmod-back') && str_contains($detail, 'taxmod-record-head'), 'the mail\'s page: subject as name, the way back, the head');
$pruefe(str_contains($detail, 'orders@shop.example') && str_contains($detail, 'einkauf@fambach.net') && str_contains($detail, esc_html__('Reader', 'taxmail')), 'the head names sender, receiver and reader');
$pruefe($frame !== '' && ! str_contains($frame, '<script') && ! str_contains($frame, 'onclick') && str_contains($frame, "default-src 'none'") && ! str_contains($frame, 'img-src data: cid: https:'),
    'the HTML stands in a sandboxed frame without scripts or events; pictures from the web blocked');
$pruefe(! preg_match('~<iframe[^>]*allow-scripts~', $detail) && ! preg_match('~<iframe[^>]*allow-same-origin~', $detail), 'the frame may neither run scripts nor act as the page');
$pruefe(str_contains($detail, esc_html__('Load pictures', 'taxmail')), 'a blocked web picture can be loaded on request');
$pruefe(str_contains($detail, esc_html(sprintf(__('Attachments (%d)', 'taxmail'), 1))) && str_contains($detail, esc_html__('Recognised', 'taxmail')) && str_contains($detail, esc_html__('Header lines', 'taxmail')), 'the views Inhalt · Text · Anhänge (1) · Erkannt · Kopfzeilen');
$pruefe(str_contains($detail, esc_html__('Assign to a dealer', 'taxmail')) && str_contains($detail, esc_html__('Discard', 'taxmail')) && str_contains($detail, MailboxPage::EML), '«Nicht erkannt»: Händler zuordnen, Verwerfen, .eml in the bar');
$pruefe(str_contains($detail, esc_html__('Newer', 'taxmail')) && str_contains($detail, esc_html(\TaxMail\WordPress\MailDetail::url('Taxmod/Nicht erkannt', 45))) && str_contains($detail, esc_html(\TaxMail\WordPress\MailDetail::url('Taxmod/Nicht erkannt', 40))), 'Stefan 01.01. (1+3+4): «Neuere» and «Ältere» lead to the rows above and below');
$pruefe(str_contains($detail, esc_html__('Save as sample', 'taxmail')) && str_contains($detail, \TaxMail\WordPress\MailDetail::SAMPLE), '«Als Muster speichern» in the bar');
$pruefe(! \Taxmod\WordPress\Import\ModelGateway::available() || (str_contains($detail, esc_html__('Attach to order', 'taxmail')) && str_contains($detail, 'rechnung.pdf')), '«An Bestellung hängen» opens a dialog naming the PDF kept as paper');
$pruefe(has_action('admin_post_' . \TaxMail\WordPress\MailDetail::SAMPLE) !== false && has_action('admin_post_' . \TaxMail\WordPress\MailDetail::ATTACH) !== false, 'the acts «Als Muster speichern» and «An Bestellung hängen» are registered');
$_GET['ansicht'] = 'anhaenge';
$files = (new \TaxMail\WordPress\MailDetail())->page('Taxmod/Nicht erkannt', 42, $raw, '0');
$pruefe(str_contains($files, 'rechnung.pdf') && str_contains($files, \TaxMail\WordPress\MailDetail::FILE), 'the attachments view lists the PDF to open');
$_GET['ansicht'] = 'erkannt';
$none = (new \TaxMail\WordPress\MailDetail())->page('Taxmod/Nicht erkannt', 42, $raw, '0');
$pruefe(str_contains($none, esc_html__('No shop reader knows this sender, so nothing is read from the mail.', 'taxmail')), '«Erkannt» says why nothing is read');
unset($_GET['ansicht']);
$pruefe(has_action('admin_post_' . \TaxMail\WordPress\MailDetail::FILE) !== false, 'the act that hands out an attachment is registered');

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
