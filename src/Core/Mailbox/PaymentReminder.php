<?php declare(strict_types=1);

namespace TaxMail\Core\Mailbox;

use Taxmod\Core\Import\Mail\MailMessage;

/**
 * A payment reminder («Zahlungserinnerung») in the subject or the body: he has to pay, so it always stays in the inbox:
 * never «Verworfen», never «Importiert», not even when a shop's reader (Amazon, Mouser …) knows the mail — before his
 * rules, before any other sorting (his word 2026-12-19: «mails mit
 * zahlungserinnerung im betreff oder im text dürfen ab sofort nicht mehr in verworfen landen, sie müssen in der inbox
 * bleiben» … «auch wenn die mail von den bekannten anbietern wie mouser, amazon … kommt»).
 */
final class PaymentReminder
{
    /** A space, a hyphen or nothing between the halves. */
    private const PATTERN = '/zahlungs[\s\-]?erinnerung/iu';
    private const INVISIBLE = '/[\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{2011}]/u';

    public static function is(MailMessage $mail): bool
    {
        foreach ([$mail->subject, $mail->text, html_entity_decode(strip_tags($mail->html), ENT_QUOTES | ENT_HTML5, 'UTF-8')] as $part) {
            // Soft hyphens, zero-width characters and the non-breaking hyphen split the word unseen (&shy; in HTML).
            if (preg_match(self::PATTERN, (string) preg_replace(self::INVISIBLE, '', $part)) === 1) {
                return true;
            }
        }

        return false;
    }
}
