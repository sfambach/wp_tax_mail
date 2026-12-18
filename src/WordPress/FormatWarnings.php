<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use TaxMail\Core\Import\FetchedMail;
use TaxMail\Core\Mailbox\FormatWatch;

/**
 * The mails FormatWatch flagged, kept until he clears them: one entry per mail (by Message-ID), newest first. Shown on
 * the «Mail» tab and as a notice on the Taxmod pages, and read by the nightly check through the ability
 * `taxmail/mailbox-status`.
 */
final class FormatWarnings
{
    public const OPTION = 'taxmail_format_warnings';
    private const KEEP = 100;

    /** Notes the mail when FormatWatch finds something wrong with it; $folder is where it ends up. */
    public static function watch(FetchedMail $result, string $folder): void
    {
        $reason = FormatWatch::verdict($result);

        if ($reason === null) {
            return;
        }

        $mail = $result->mail;
        $key = $mail->messageId !== '' ? $mail->messageId : 'uid:' . $mail->uid;
        $all = self::all();

        if (isset($all[$key])) {
            return;
        }

        $all = [$key => [
            'reason'  => $reason,
            'reader'  => (string) $result->parserKey,
            'error'   => mb_substr((string) $result->error, 0, 300),
            'sender'  => $mail->fromAddress,
            'subject' => mb_substr($mail->subject, 0, 200),
            'date'    => $mail->date?->setTimezone(wp_timezone())->format('Y-m-d H:i') ?? '',
            'folder'  => $folder,
            'seen'    => current_time('mysql'),
        ]] + $all;

        update_option(self::OPTION, array_slice($all, 0, self::KEEP, true), false);
    }

    /** @return array<string, array{reason: string, reader: string, error: string, sender: string, subject: string, date: string, folder: string, seen: string}> */
    public static function all(): array
    {
        $all = get_option(self::OPTION, []);

        return is_array($all) ? $all : [];
    }

    public static function clear(): void
    {
        delete_option(self::OPTION);
    }

    public static function reasonText(string $reason): string
    {
        return match ($reason) {
            FormatWatch::FAILED     => __('the reader failed on it', 'taxmail'),
            FormatWatch::NO_READER  => __('an order mail no reader knows', 'taxmail'),
            FormatWatch::INCOMPLETE => __('order without items, total or number', 'taxmail'),
            default                 => $reason,
        };
    }
}
