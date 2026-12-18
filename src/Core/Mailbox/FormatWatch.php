<?php declare(strict_types=1);

namespace TaxMail\Core\Mailbox;

use TaxMail\Core\Import\FetchedMail;
use TaxMail\Core\Import\FetchOutcome;
use Taxmod\Core\Import\ProposalKind;

/**
 * Tells when a mail that should have become an order did not — so a shop that changed its mails, or a shop no reader
 * knows yet, is noticed instead of failing without a word. Stefan, 2026-12-18: «Merken wir eigentlich, wenn irgendeine
 * Mail das Format ändert? … Detektoren …, die warnen». An order from notebooksbilliger.de had waited unread for days.
 *
 * ```mermaid
 * flowchart LR
 *   F{"outcome"} -->|reader threw| R["reader failed"]
 *   F -->|no reader, order words, no carrier| N["no reader"]
 *   F -->|order without items, total and number| I["incomplete"]
 *   F -->|else| O["fine"]
 * ```
 */
final class FormatWatch
{
    public const FAILED = 'failed';
    public const NO_READER = 'no_reader';
    public const INCOMPLETE = 'incomplete';

    /** Words of a shop's order, shipping or invoice mail, German and English. */
    private const ORDER_WORDS = '/\b(Bestellung|Bestellnr|Auftragsbest[äa]tigung|Rechnung|Versandbest[äa]tigung|Order\s+(?:confirm|number|#|shipped)|Invoice|Your order)/iu';

    /** The reason as one of the constants above, or null when nothing is wrong. */
    public static function verdict(FetchedMail $result): ?string
    {
        if ($result->outcome === FetchOutcome::Failed) {
            return self::FAILED;
        }

        if ($result->outcome === FetchOutcome::Unrecognised) {
            $mail = $result->mail;

            return ! CarrierNotice::is($mail) && preg_match(self::ORDER_WORDS, $mail->subject) === 1 ? self::NO_READER : null;
        }

        $proposal = $result->proposal;

        // An order confirmation without items, total and number is a reader that no longer finds its fields.
        if ($result->outcome === FetchOutcome::Proposed && $proposal !== null && $proposal->kind === ProposalKind::Ordered
            && $proposal->lines === [] && $proposal->total === null && ($proposal->orderNumber === '' || $proposal->numberMissing)) {
            return self::INCOMPLETE;
        }

        return null;
    }
}
