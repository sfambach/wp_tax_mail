<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use TaxMail\Core\Imap\ImapException;

/**
 * `taxmail/mailbox-status` (read only): what waits in the mailbox and what FormatWatch flagged, so the nightly check can
 * name unprocessed mails in the morning without anyone opening the mail program.
 */
final class MailAbilities
{
    private const MAX_MAILS = 50;

    public function register(): void
    {
        if (! function_exists('wp_register_ability') || ! class_exists(\Taxmod\WordPress\ModelAbilities::class)) {
            return;
        }

        wp_register_ability('taxmail/mailbox-status', [
            'label'               => __('Read the mailbox status', 'taxmail'),
            'description'         => __('Read only: how many mails wait in the mail import\'s inbox and in «Nicht erkannt», sender, subject and date of the newest (at most limit each), the mails the format check flagged (a reader failed, an order mail no reader knows, an order read without items, total and number) and the last problem of the fetch. Moves nothing.', 'taxmail'),
            'category'            => \Taxmod\WordPress\ModelAbilities::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_MAILS, 'default' => 20]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): array => self::status(is_array($input) ? (int) ($input['limit'] ?? 20) : 20),
            'permission_callback' => static fn (): bool => current_user_can(Plugin::CAPABILITY),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /** @return array<string, mixed> */
    private static function status(int $limit): array
    {
        $limit = max(1, min(self::MAX_MAILS, $limit));

        try {
            $folders = (new MailSource(Settings::load()))->waiting($limit);
            $error = null;
        } catch (ImapException $failure) {
            $folders = [];
            $error = $failure->getMessage();
        }

        $warnings = [];

        foreach (FormatWarnings::all() as $key => $warning) {
            $warnings[] = ['message_id' => $key, 'reason' => $warning['reason'], 'reason_text' => FormatWarnings::reasonText($warning['reason'])] + $warning;
        }

        return [
            'folders'        => $folders,
            'mailbox_error'  => $error,
            'warnings'       => $warnings,
            'last_problem'   => (string) get_option(MailSource::LAST_FAILURE, ''),
            'settings_url'   => Plugin::tabUrl(),
        ];
    }
}
