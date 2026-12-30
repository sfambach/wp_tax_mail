<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use Taxmod\WordPress\Import\InboxTable;

/**
 * Stefan 30.12.2026 (card «Postfach so umbauen wie im Bild», «Ja, wie im Bild»): the column «Gehört zu» of the mailbox — which
 * orders the modeller's inbox read from a mail, found by the Message-ID the mail source keeps beside each proposal
 * ({@see MailSource::incoming()}), and how far each got (open in the inbox, taken, discarded). Read only; the modeller's inbox
 * table does the reading (D-1186), from Modeller 0.2 with InboxTable::byEvidence — before that the column stays empty.
 */
final class MailOrders
{
    /**
     * @param list<string> $messageIds
     * @return array<string, list<array{platform: string, number: string, status: string}>> Message-ID → its orders
     */
    public static function of(array $messageIds): array
    {
        return method_exists(InboxTable::class, 'byEvidence') ? (new InboxTable())->byEvidence(MailSource::KEY, 'message_id', $messageIds) : [];
    }
}
