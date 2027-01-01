<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use TaxMail\Core\Imap\ImapException;
use TaxMail\Core\Mailbox\MailView;
use Taxmod\Core\Import\Mail\MailMessage;
use Taxmod\Core\Import\Mail\MimeParser;
use Taxmod\Core\Import\Mail\MultiOrderMailParser;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;

/**
 * Stefan 01.01.2027 («Jetzt für die Detailansicht. Und ja, irgendwie sollte das noch mehr Funktionen haben»): one mail of the
 * mailbox as a record page — the head (from, to, date, folder, reader, «Gehört zu»), the mail's acts in the bar as in its row,
 * and the views
 *
 * - «Inhalt»: the mail as its sender laid it out, in a sandboxed frame ({@see MailView}); pictures from the web only on «Bilder laden»;
 * - «Text»: what the shop readers read — the text after forwarding headers, line for line;
 * - «Anhänge»: the files it carries, each to open or save;
 * - «Erkannt»: what the reader that knows the sender reads from it right now (order, tracking, lines), or why it reads nothing;
 * - «Kopfzeilen»: the mail's own header lines.
 *
 * ```mermaid
 * flowchart LR
 *   L["Postfach: Zeile"] -->|Betreff / Ansehen| D["Detail: Kopf · Leiste · Reiter"]
 *   D -->|Zurück| L
 * ```
 *
 * The mail is read with BODY.PEEK: looking at it marks nothing read and moves nothing.
 */
final class MailDetail
{
    public const FILE = 'taxmail_mailbox_file';

    public const ATTACH = 'taxmail_mailbox_attach';

    public const SAMPLE = 'taxmail_mailbox_sample';

    /** The views, slug → label. */
    private const VIEWS = ['inhalt', 'text', 'anhaenge', 'erkannt', 'kopf'];

    /** Files a browser may show in its own tab; every other one is saved (an HTML or SVG attachment must never run here). */
    private const SHOWN_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'text/plain'];

    public static function url(string $folder, int $uid, string $view = '', array $more = []): string
    {
        return MailboxPage::url(['ordner' => $folder, 'uid' => $uid, ...($view === '' ? [] : ['ansicht' => $view]), ...$more]);
    }

    public function render(string $folder, int $uid, string $version): string
    {
        $back = MailboxPage::url(['ordner' => $folder]);

        try {
            $read = (new MailSource(Settings::load()))->mail($folder, $uid);
        } catch (ImapException $e) {
            $read  = null;
            $error = $e->getMessage();
        }

        if ($read === null) {
            return Screen::record(__('Mail', 'taxmail'), [
                'kind'      => __('Mail', 'taxmail'),
                'name'      => '',
                'back'      => $back,
                'backLabel' => __('Mailbox', 'taxmail'),
                'details'   => '<div class="notice notice-error"><p>' . esc_html(isset($error)
                    /* translators: %s: the server's answer */
                    ? sprintf(__('This mail is not in the folder (any more) – moved or read meanwhile? %s', 'taxmail'), $error)
                    : __('This folder is not shown here.', 'taxmail')) . '</p></div>',
            ], $version, __('Logistics', 'taxmail'));
        }

        return $this->page($folder, $uid, $read['raw'], $version, $read['uids']);
    }

    /**
     * The page of a mail already read from the server — its own step, so a check can draw it without a mailbox.
     *
     * @param list<int> $uids the folder's mails, for «Neuere» / «Ältere»
     */
    public function page(string $folder, int $uid, string $raw, string $version, array $uids = []): string
    {
        $back    = MailboxPage::url(['ordner' => $folder]);
        $plan    = Settings::load()->folders;
        $headers = MailView::headers($raw);
        $line    = MailSource::headerLine((string) strstr(str_replace("\r\n", "\n", $raw), "\n\n", true) ?: $raw);
        $mail    = (new MimeParser())->parse($uid, $raw);
        $reader  = MailboxPage::reader($line);
        $orders  = MailOrders::of([$line['message_id']])[$line['message_id']] ?? [];
        $view    = sanitize_key((string) ($_GET['ansicht'] ?? ''));
        $view    = in_array($view, self::VIEWS, true) ? $view : 'inhalt';
        $files   = $mail->attachments;
        $label   = [
            'inhalt'   => __('Content', 'taxmail'),
            'text'     => __('Text as read', 'taxmail'),
            /* translators: %d: number of attachments */
            'anhaenge' => sprintf(__('Attachments (%d)', 'taxmail'), count($files)),
            'erkannt'  => __('Recognised', 'taxmail'),
            'kopf'     => __('Header lines', 'taxmail'),
        ];

        $facts = array_values(array_filter([
            [__('From', 'taxmail'), esc_html($line['sender'])],
            [__('To', 'taxmail'), esc_html(MailView::header($headers, 'To'))],
            MailView::header($headers, 'Cc') === '' ? null : [__('Cc', 'taxmail'), esc_html(MailView::header($headers, 'Cc'))],
            [__('Date', 'taxmail'), esc_html($line['date'])],
            [__('Folder', 'taxmail'), esc_html((string) preg_replace('~^.*/~', '', $folder))],
            [__('Reader', 'taxmail'), $reader === '' ? '<span class="taxmod-error">' . esc_html__('none', 'taxmail') . '</span>' : esc_html($reader)],
            [__('Belongs to', 'taxmail'), MailboxPage::belongsTo($orders)],
        ]));

        return Screen::record(__('Mail', 'taxmail'), [
            'kind'      => __('Mail', 'taxmail'),
            'name'      => $line['subject'] === '' ? __('(no subject)', 'taxmail') : $line['subject'],
            'back'      => $back,
            'backLabel' => __('Mailbox', 'taxmail'),
            'head'      => ['facts' => $facts, 'line' => esc_html(sprintf(/* translators: %d: the mail's number on the server */ __('Mail %d', 'taxmail'), $uid))],
            'bar'       => Bar::buttons([self::walk($folder, $uid, $uids), self::acts($folder, $uid, $line, $reader, $orders !== [], $plan), self::more($folder, $uid, $mail, $line, $reader)]),
            'views'     => Screen::recordViews(array_map(static fn (string $slug): array => [$slug, $label[$slug]], self::VIEWS), $view,
                static fn (string $slug): string => self::url($folder, $uid, $slug)),
            'details'   => self::notice() . match ($view) {
                'text'     => self::text($mail),
                'anhaenge' => self::files($folder, $uid, $files),
                'erkannt'  => self::recognised($mail, $folder, $line['address'], $plan),
                'kopf'     => Table::plain([[__('Header', 'taxmail')], [__('Value', 'taxmail')]], array_map(static fn (array $h): array => [esc_html($h[0]), esc_html($h[1])], $headers)),
                default    => self::content($mail, $folder, $uid),
            },
        ], $version, __('Logistics', 'taxmail'));
    }

    /**
     * Stefan 01.01.2027 (card «1+3+4»): «Neuere» and «Ältere» — the rows above and below in the list, without going back to it.
     *
     * @param list<int> $uids
     * @return list<string>
     */
    private static function walk(string $folder, int $uid, array $uids): array
    {
        $near = MailView::neighbours($uids, $uid);

        return [
            $near['newer'] === null ? '' : ListPage::button(__('Newer', 'taxmail'), self::url($folder, $near['newer']), icon: 'arrow-left-alt2'),
            $near['older'] === null ? '' : ListPage::button(__('Older', 'taxmail'), self::url($folder, $near['older']), icon: 'arrow-right-alt2'),
        ];
    }

    /**
     * Stefan 01.01.2027 (card «1+3+4»): «An Bestellung hängen» — the mail's PDFs (else the mail itself) as a record «Rechnung»
     * linked to an order he names, and the mail into «Importiert»; «Als Muster speichern» — the mail as a sample for a new reader.
     *
     * @param array{address: string} $line
     * @return list<string>
     */
    private static function more(string $folder, int $uid, MailMessage $mail, array $line, string $reader): array
    {
        $hidden = static fn (string $action): string => '<input type="hidden" name="action" value="' . esc_attr($action) . '"><input type="hidden" name="ordner" value="' . esc_attr($folder) . '">'
            . '<input type="hidden" name="uid" value="' . esc_attr((string) $uid) . '">' . wp_nonce_field($action, '_wpnonce', true, false);
        $guess  = self::guess($mail, $reader);
        $pdfs   = $mail->pdfs();
        $papers = $pdfs === [] ? esc_html__('The mail has no PDF: the mail itself (.eml) is kept as the paper.', 'taxmail')
            /* translators: %s: file names */
            : esc_html(sprintf(__('Kept as papers: %s', 'taxmail'), implode(', ', array_map(static fn ($file): string => $file->fileName, $pdfs))));
        $body   = '<p><label>' . esc_html__('Shop', 'taxmail') . '<br><input type="text" class="regular-text" name="shop" value="' . esc_attr($guess['shop']) . '" required></label></p>'
            . '<p><label>' . esc_html__('Order number', 'taxmail') . '<br><input type="text" class="regular-text" name="nummer" value="' . esc_attr($guess['number']) . '" required></label></p>'
            . '<p class="description">' . $papers . ' ' . esc_html__('The mail then moves to «Imported».', 'taxmail') . '</p>';
        $attach = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">' . $hidden(self::ATTACH)
            . ListPage::dialogAction('taxmail-attach-' . $uid, __('Attach to order', 'taxmail'), __('Attach to an order', 'taxmail'), $body, 'do', 'attach', __('Attach', 'taxmail'), icon: 'paperclip',
                tooltip: __('Keep the mail\'s PDF as an invoice record of an order', 'taxmail'), needs: 'nummer', needsTitle: __('Enter the order number first.', 'taxmail'))
            . '</form>';
        $sample = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">' . $hidden(self::SAMPLE)
            . ListPage::button(__('Save as sample', 'taxmail'), icon: 'media-text', attributes: ['title' => __('Save the mail as text sample so a reader for this sender can be written', 'taxmail')]) . '</form>';

        return \Taxmod\WordPress\Import\ModelGateway::available() ? [$attach, $sample] : [$sample];
    }

    /**
     * Shop and order number for the dialog: what the reader reads, else the reader's shop and a number from the subject.
     *
     * @return array{shop: string, number: string}
     */
    private static function guess(MailMessage $mail, string $reader): array
    {
        $parser = Plugin::registry()->parserFor($mail);

        try {
            $first = $parser === null ? null : ($parser instanceof MultiOrderMailParser ? ($parser->parseAll($mail)[0] ?? null) : $parser->parse($mail));
        } catch (\Throwable) {
            $first = null;
        }

        if ($first !== null && ! $first->numberMissing && $first->orderNumber !== '') {
            return ['shop' => $first->platform, 'number' => $first->orderNumber];
        }

        return ['shop' => $reader, 'number' => preg_match('~\b([A-Z]{0,3}[-\d]{6,})\b~', $mail->subject, $m) === 1 ? $m[1] : ''];
    }

    private static function notice(): string
    {
        return empty($_GET['muster']) ? '' : '<div class="notice notice-success"><p>' . esc_html__('Saved as sample – a reader for this sender can now be written from it.', 'taxmail') . '</p></div>';
    }

    /**
     * The mail's acts, as its row has them, with their words: «Jetzt lesen», «Händler zuordnen», «Verwerfen» while it is open;
     * «Zurück in Posteingang» once it is done; «.eml» always.
     *
     * @param array{address: string} $line
     * @return list<string>
     */
    private static function acts(string $folder, int $uid, array $line, string $reader, bool $filed, \TaxMail\Core\Mailbox\FolderPlan $plan): array
    {
        $acts = [];

        if ($folder === $plan->inbox && $reader !== '' && ! $filed) {
            $acts[] = self::act(MailboxPage::READ, $folder, $uid, 'update', __('Read now', 'taxmail'));
        }

        if ($folder === $plan->unrecognised) {
            $acts[] = ListPage::button(__('Assign to a dealer', 'taxmail'), add_query_arg(MailboxPage::RULE, rawurlencode($line['address']), Plugin::tabUrl()) . '#taxmail-rules', icon: 'admin-users');
        }

        if (in_array($folder, [$plan->inbox, $plan->unrecognised], true)) {
            $acts[] = self::act(MailboxPage::DISCARD, $folder, $uid, 'dismiss', __('Discard', 'taxmail'));
        } else {
            $acts[] = self::act(MailboxPage::MOVE, $folder, $uid, 'undo', __('Back to inbox', 'taxmail'));
        }

        $acts[] = ListPage::button(__('.eml', 'taxmail'), wp_nonce_url(add_query_arg(['action' => MailboxPage::EML, 'ordner' => $folder, 'uid' => $uid], admin_url('admin-post.php')), MailboxPage::EML), icon: 'download');

        return $acts;
    }

    private static function act(string $action, string $folder, int $uid, string $icon, string $label): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr($action) . '"><input type="hidden" name="ordner" value="' . esc_attr($folder) . '">'
            . '<input type="hidden" name="selected[]" value="' . esc_attr((string) $uid) . '">' . wp_nonce_field($action, '_wpnonce', true, false)
            . ListPage::button($label, icon: $icon) . '</form>';
    }

    /** «Inhalt»: the HTML in a closed frame, with «Bilder laden» while it holds pictures from the web; a plain mail as text. */
    private static function content(MailMessage $mail, string $folder, int $uid): string
    {
        if ($mail->html === '') {
            return '<pre class="taxmod-code">' . esc_html($mail->text === '' ? __('The mail has no text.', 'taxmail') : $mail->text) . '</pre>';
        }

        $remote = ! empty($_GET['bilder']);
        $count  = MailView::remoteImages($mail->html);
        $hint   = '';

        if ($count > 0) {
            $hint = '<p class="description">' . ($remote
                ? esc_html__('Pictures from the web are loaded – the sender can see that the mail was opened.', 'taxmail') . ' ' . ListPage::button(__('Block pictures', 'taxmail'), self::url($folder, $uid), icon: 'hidden')
                /* translators: %d: number of pictures */
                : esc_html(sprintf(_n('%d picture from the web is blocked – loading it tells the sender that the mail was opened.', '%d pictures from the web are blocked – loading them tells the sender that the mail was opened.', $count, 'taxmail'), $count))
                    . ' ' . ListPage::button(__('Load pictures', 'taxmail'), self::url($folder, $uid, '', ['bilder' => 1]), icon: 'format-image')) . '</p>';
        }

        // No script, no same origin, links open in a tab of their own; the document's own policy blocks every request (MailView).
        return $hint . '<iframe class="taxmail-mail-frame" title="' . esc_attr__('Mail content', 'taxmail') . '" width="100%" height="640"'
            . ' sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" srcdoc="' . esc_attr(MailView::frame($mail->html, $remote)) . '"></iframe>';
    }

    /** «Text»: what the readers read — a forwarded mail from the original's part on. */
    private static function text(MailMessage $mail): string
    {
        return '<p class="description">' . esc_html__('This is the text the shop readers read: forwarding headers are cut off, the HTML is turned into lines.', 'taxmail') . '</p>'
            . '<pre class="taxmod-code">' . esc_html($mail->lines() === [] ? __('The mail has no text.', 'taxmail') : implode("\n", $mail->lines())) . '</pre>';
    }

    /**
     * «Anhänge»: each file with its type and size; PDF, pictures and text open in a new tab, the rest is saved.
     *
     * @param list<\Taxmod\Core\Import\Mail\MailAttachment> $files
     */
    private static function files(string $folder, int $uid, array $files): string
    {
        $rows = [];

        foreach ($files as $n => $file) {
            $url    = wp_nonce_url(add_query_arg(['action' => self::FILE, 'ordner' => $folder, 'uid' => $uid, 'datei' => $n], admin_url('admin-post.php')), self::FILE);
            $shown  = in_array(strtolower($file->mimeType), self::SHOWN_TYPES, true);
            $name   = $file->fileName === '' ? sprintf(/* translators: %d: position */ __('Attachment %d', 'taxmail'), $n + 1) : $file->fileName;
            $rows[] = [
                $shown ? '<a href="' . esc_url($url . '&zeigen=1') . '" target="_blank" rel="noopener">' . esc_html($name) . '</a>' : esc_html($name),
                esc_html($file->mimeType),
                esc_html(size_format(strlen($file->content))),
                ($shown ? ListPage::iconButton('external', __('Open', 'taxmail'), $url . '&zeigen=1', attributes: ['target' => '_blank', 'rel' => 'noopener']) : '')
                    . ListPage::iconButton('download', __('Save', 'taxmail'), $url),
            ];
        }

        return Table::plain([[__('File', 'taxmail')], [__('Type', 'taxmail')], [__('Size', 'taxmail')], [__('Actions', 'taxmail')]], $rows, __('The mail carries no files.', 'taxmail'));
    }

    /**
     * «Erkannt»: the reader that knows the sender reads the mail now, as the fetch would — nothing is written or moved. What it
     * reads, or the reason it reads nothing, so a mail in «Nicht erkannt» tells what is missing.
     */
    private static function recognised(MailMessage $mail, string $folder, string $address, \TaxMail\Core\Mailbox\FolderPlan $plan): string
    {
        $parser = Plugin::registry()->parserFor($mail);

        if ($parser === null) {
            return '<p>' . esc_html__('No shop reader knows this sender, so nothing is read from the mail.', 'taxmail') . '</p>'
                . ($folder === $plan->unrecognised ? '<p>' . ListPage::button(__('Assign to a dealer', 'taxmail'), add_query_arg(MailboxPage::RULE, rawurlencode($address), Plugin::tabUrl()) . '#taxmail-rules', icon: 'admin-users') . '</p>' : '');
        }

        try {
            $proposals = $parser instanceof MultiOrderMailParser ? $parser->parseAll($mail) : [$parser->parse($mail)];
        } catch (\Throwable $e) {
            /* translators: 1: reader, 2: its message */
            return '<div class="notice notice-warning"><p>' . esc_html(sprintf(__('The reader «%1$s» knows the sender but cannot read this mail: %2$s', 'taxmail'), $parser->shopName(), $e->getMessage())) . '</p></div>';
        }

        /* translators: %s: reader */
        $html = '<p class="description">' . esc_html(sprintf(__('What the reader «%s» reads from the mail now – a preview, nothing is written.', 'taxmail'), $parser->shopName())) . '</p>';

        foreach ($proposals as $proposal) {
            $html .= self::proposal($proposal);
        }

        return $html;
    }

    private static function proposal(OrderProposal $proposal): string
    {
        $facts = array_filter([
            [__('Kind', 'taxmail'), self::kind($proposal->kind->value)],
            [__('Order', 'taxmail'), trim($proposal->platform . ' ' . ($proposal->numberMissing ? __('(no number)', 'taxmail') : $proposal->orderNumber))],
            [__('Order date', 'taxmail'), (string) $proposal->orderDate],
            [__('Shipped', 'taxmail'), (string) $proposal->shippedDate],
            [__('Expected delivery', 'taxmail'), (string) ($proposal->expectedDelivery ?? $proposal->deliveryWindow)],
            [__('Shipper', 'taxmail'), (string) $proposal->shipper],
            [__('Tracking numbers', 'taxmail'), implode(', ', $proposal->trackingNumbers)],
            [__('Shipping', 'taxmail'), $proposal->shippingCost === null ? '' : $proposal->shippingCost . ' ' . $proposal->currency],
            [__('Total', 'taxmail'), $proposal->total === null ? '' : $proposal->total . ' ' . $proposal->currency],
        ], static fn (array $fact): bool => trim($fact[1]) !== '');

        $lines = array_map(static fn (\Taxmod\Core\Import\ProposalLine $line): array => [
            esc_html($line->title),
            esc_html($line->quantity === null ? '—' : (string) $line->quantity),
            esc_html($line->unitPrice === null ? '—' : $line->unitPrice . ' ' . $proposal->currency),
            esc_html((string) $line->articleNumber),
        ], $proposal->lines);

        return Table::plain([], array_map(static fn (array $fact): array => [esc_html($fact[0]), esc_html($fact[1])], array_values($facts)))
            . ($lines === [] ? '' : Table::plain([[__('Item', 'taxmail')], [__('Quantity', 'taxmail')], [__('Unit price', 'taxmail')], [__('Article no.', 'taxmail')]], $lines));
    }

    private static function kind(string $kind): string
    {
        return match ($kind) {
            'ordered'    => __('Order confirmation', 'taxmail'),
            'shipped'    => __('Shipped', 'taxmail'),
            'delivered'  => __('Delivered', 'taxmail'),
            'cancelled'  => __('Cancelled', 'taxmail'),
            'refunded'   => __('Refunded', 'taxmail'),
            'invoice'    => __('Invoice', 'taxmail'),
            'paid'       => __('Payment', 'taxmail'),
            'no_receipt' => __('No order (advertising, newsletter)', 'taxmail'),
            default      => $kind,
        };
    }

    /** admin-post (Stefan 01.01.2027 «Als Muster speichern»): the mail as a text sample; back to its page. */
    public static function handleSample(): string
    {
        [$folder, $uid, $read] = self::posted(self::SAMPLE);

        if (! SampleMails::add((new MimeParser())->parse($uid, $read['raw']))) {
            ListPage::fail(__('The sample could not be written.', 'taxmail'), self::url($folder, $uid));
        }

        return self::url($folder, $uid, '', ['muster' => 1]);
    }

    /**
     * admin-post (Stefan 01.01.2027 «An Bestellung hängen»): the order he names is looked up as the inbox looks it up; each PDF
     * of the mail (else the mail as .eml) goes sealed into the document store and becomes a record «Rechnung» linked to the
     * order (D-1024) — through the modeller's change list and taxmod/write-data, as the inbox writes it. Then the mail is done:
     * «Importiert». A paper the order already holds (same number) is not written twice.
     */
    public static function handleAttach(): string
    {
        [$folder, $uid, $read] = self::posted(self::ATTACH);
        $shop   = sanitize_text_field(wp_unslash((string) ($_POST['shop'] ?? '')));
        $number = sanitize_text_field(wp_unslash((string) ($_POST['nummer'] ?? '')));
        $back   = self::url($folder, $uid);

        if ($number === '' || ! \Taxmod\WordPress\Import\ModelGateway::available()) {
            ListPage::fail(__('Enter the order number first.', 'taxmail'), $back);
        }

        $gateway = new \Taxmod\WordPress\Import\ModelGateway(\Taxmod\WordPress\Import\Targets::load());
        $order   = $gateway->findOrder($shop, $number);
        $target  = $order instanceof \Taxmod\Core\Import\ExistingOrder ? $gateway->writingTarget() : null;

        if ($order instanceof \WP_Error || $target instanceof \WP_Error) {
            ListPage::fail(($order instanceof \WP_Error ? $order : $target)->get_error_message(), $back);
        }

        if ($target !== null && ! $target->takesInvoices()) {
            ListPage::fail(__('The model has no invoices to keep papers in (Import settings › Invoices node).', 'taxmail'), $back);
        }

        if ($order === null || $target === null) {
            /* translators: 1: shop, 2: order number */
            ListPage::fail(sprintf(__('No order %1$s %2$s was found.', 'taxmail'), $shop, $number), $back);
        }

        $mail    = (new MimeParser())->parse($uid, $read['raw']);
        $builder = new \Taxmod\Core\Import\ChangeListBuilder($target);
        $note    = sprintf(/* translators: 1: subject, 2: date */ __('Mailbox: «%1$s» of %2$s, attached by hand', 'taxmail'), $mail->subject, $mail->date?->format('Y-m-d') ?? '');
        $papers  = $mail->pdfs() === []
            ? [['mail-' . $uid . '.eml', 'message/rfc822', $read['raw'], sprintf(/* translators: %s: date */ __('Mail %s', 'taxmail'), $mail->date?->format('Y-m-d') ?? (string) $uid)]]
            : array_map(static fn ($file): array => [$file->fileName, 'application/pdf', $file->content, (string) preg_replace('~\.pdf$~i', '', $file->fileName)], $mail->pdfs());
        $written = 0;

        foreach ($papers as [$name, $type, $content, $paper]) {
            $facts    = new \Taxmod\Core\Import\InvoiceFacts($paper, $mail->date?->format('Y-m-d'), null, null, \Taxmod\WordPress\Import\Documents::put($content, $name, $type));
            $proposal = new \Taxmod\Core\Import\OrderProposal($shop, $number, \Taxmod\Core\Import\ProposalKind::Invoice, invoice: $facts, source: 'mail');
            $changes  = $builder->invoice($order, $proposal, $note);

            if ($changes === []) {
                continue;
            }

            $result = $gateway->write($changes);

            if ($result instanceof \WP_Error) {
                ListPage::fail($result->get_error_message(), $back);
            }

            ++$written;
        }

        try {
            (new MailSource(Settings::load()))->fileAway($folder, [$uid]);
        } catch (ImapException $e) {
            ListPage::fail(sprintf(__('The papers hang on the order, but the mail could not be moved: %s', 'taxmail'), $e->getMessage()), $back);
        }

        return MailboxPage::url(['ordner' => $folder, 'angehaengt' => $written, 'bestellung' => trim($shop . ' ' . $number)]);
    }

    /**
     * The right, the nonce, the folder, the UID and the mail of a posted act of the page.
     *
     * @return array{0: string, 1: int, 2: array{raw: string, uids: list<int>}}
     */
    private static function posted(string $action): array
    {
        if (! current_user_can(MailboxPage::RIGHT)) {
            ListPage::fail(__('No permission.', 'taxmail'), MailboxPage::url());
        }

        ListPage::nonce($action);

        $folder = sanitize_text_field(wp_unslash((string) ($_POST['ordner'] ?? '')));
        $uid    = absint($_POST['uid'] ?? 0);

        try {
            $read = $uid === 0 ? null : (new MailSource(Settings::load()))->mail($folder, $uid);
        } catch (ImapException $e) {
            ListPage::fail(sprintf(__('The mailbox could not be read: %s', 'taxmail'), $e->getMessage()), MailboxPage::url(['ordner' => $folder]));
        }

        if ($read === null) {
            ListPage::fail(__('This mail does not exist.', 'taxmail'), MailboxPage::url(['ordner' => $folder]));
        }

        return [$folder, $uid, $read];
    }

    /** admin-post: one attached file — PDF, pictures and text shown when asked, everything else only saved. */
    public static function handleFile(): void
    {
        if (! current_user_can(MailboxPage::RIGHT)) {
            ListPage::fail(__('No permission.', 'taxmail'), MailboxPage::url());
        }

        ListPage::nonce(self::FILE);

        $folder = sanitize_text_field(wp_unslash((string) ($_GET['ordner'] ?? '')));
        $uid    = absint($_GET['uid'] ?? 0);
        $n      = absint($_GET['datei'] ?? 0);

        try {
            $raw = $uid === 0 ? null : (new MailSource(Settings::load()))->mail($folder, $uid)['raw'] ?? null;
        } catch (ImapException $e) {
            ListPage::fail(sprintf(__('The mailbox could not be read: %s', 'taxmail'), $e->getMessage()), MailboxPage::url(['ordner' => $folder]));
        }

        $file = $raw === null ? null : ((new MimeParser())->parse($uid, $raw)->attachments[$n] ?? null);

        if ($file === null) {
            ListPage::fail(__('This file does not exist.', 'taxmail'), MailboxPage::url(['ordner' => $folder]));
        }

        $type  = strtolower($file->mimeType);
        $shown = ! empty($_GET['zeigen']) && in_array($type, self::SHOWN_TYPES, true);
        $name  = sanitize_file_name($file->fileName === '' ? 'anhang-' . ($n + 1) : $file->fileName);

        nocache_headers();
        header('Content-Type: ' . ($shown ? $type . ($type === 'text/plain' ? '; charset=utf-8' : '') : 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: ' . ($shown ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        header('Content-Length: ' . strlen($file->content));
        // The file as the mail carries it — no markup of ours, so nothing to escape.
        echo $file->content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
}
