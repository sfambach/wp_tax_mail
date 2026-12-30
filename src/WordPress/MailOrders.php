<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use Taxmod\WordPress\Import\InboxTable;

/**
 * Stefan 30.12.2026 (card «Postfach so umbauen wie im Bild», «Ja, wie im Bild»): the column «Gehört zu» of the mailbox — which
 * orders the modeller's inbox read from a mail, found by the Message-ID the mail source keeps beside each proposal
 * ({@see MailSource::incoming()}), and how far each got (open in the inbox, taken, discarded). Read only; the modeller's inbox
 * table does the reading (D-1186) with InboxTable::byEvidence from {@see Plugin::ORDERS_MODELLER} on — before that the column
 * stays empty. Gated by version, not method_exists() (D-1422).
 */
final class MailOrders
{
    /**
     * @param list<string> $messageIds
     * @return array<string, list<array{platform: string, number: string, status: string}>> Message-ID → its orders
     */
    public static function of(array $messageIds): array
    {
        return version_compare(\Taxmod\WordPress\Plugin::VERSION, Plugin::ORDERS_MODELLER, '>=') ? (new InboxTable())->byEvidence(MailSource::KEY, 'message_id', $messageIds) : [];
    }
}
