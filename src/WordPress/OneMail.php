<?php declare(strict_types=1);

namespace TaxMail\WordPress;

use Taxmod\Core\Import\FetchBatch;
use Taxmod\Core\Import\SearchingSource;

/**
 * Stefan 30.12.2026 «Jetzt lesen» on the mailbox page: the mail source asked for one mail of the inbox by its UID. It files under
 * the mail source's key, so the modeller's inbox keeps one proposal per mail as for the fetch, and settling it moves the mail.
 */
final class OneMail implements SearchingSource
{
    public function __construct(private readonly MailSource $source)
    {
    }

    public function key(): string
    {
        return $this->source->key();
    }

    public function label(): string
    {
        return $this->source->label();
    }

    /** @param string $text the mail's UID in the inbox */
    public function search(string $text): FetchBatch
    {
        return $this->source->readOne(absint($text));
    }
}
