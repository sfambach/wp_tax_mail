<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use Taxmod\WordPress\Import\InboxSchema;

/**
 * Stefan 30.12.2026 (card «Postfach so umbauen wie im Bild», «Ja, wie im Bild»): the column «Gehört zu» of the mailbox — which
 * orders the modeller's inbox read from a mail, found by the Message-ID the mail source keeps beside each proposal
 * ({@see MailSource::incoming()}), and how far each got (open in the inbox, taken, discarded). Read only.
 */
final class MailOrders
{
    /**
     * @param list<string> $messageIds
     * @return array<string, list<array{platform: string, number: string, status: string}>> Message-ID → its orders
     */
    public static function of(array $messageIds): array
    {
        global $wpdb;

        $messageIds = array_values(array_unique(array_filter($messageIds)));

        if ($messageIds === [] || ! class_exists(InboxSchema::class)) {
            return [];
        }

        $likes = implode(' OR ', array_fill(0, count($messageIds), 'evidence LIKE %s'));
        $args  = array_map(static fn (string $id): string => '%' . $wpdb->esc_like(trim((string) wp_json_encode($id), '"')) . '%', $messageIds);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the modeller's own; the values are prepared.
        $rows  = (array) $wpdb->get_results($wpdb->prepare('SELECT platform, order_number, status, evidence FROM ' . InboxSchema::table() . " WHERE source = %s AND ({$likes}) ORDER BY id", MailSource::KEY, ...$args), ARRAY_A);
        $found = [];

        foreach ($rows as $row) {
            $id = (string) (((array) json_decode((string) ($row['evidence'] ?? ''), true))['message_id'] ?? '');

            if (in_array($id, $messageIds, true)) {
                $found[$id][] = ['platform' => (string) $row['platform'], 'number' => (string) $row['order_number'], 'status' => (string) $row['status']];
            }
        }

        return $found;
    }
}
