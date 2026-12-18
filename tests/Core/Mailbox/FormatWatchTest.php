<?php declare(strict_types=1);

namespace TaxMail\Tests\Core\Mailbox;

use PHPUnit\Framework\TestCase;
use TaxMail\Core\Import\FetchedMail;
use TaxMail\Core\Import\FetchOutcome;
use TaxMail\Core\Mailbox\FormatWatch;
use Taxmod\Core\Import\Mail\MailMessage;
use Taxmod\Core\Import\Mail\MimeParser;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;

final class FormatWatchTest extends TestCase
{
    public function testAReaderThatThrowsIsReported(): void
    {
        self::assertSame(FormatWatch::FAILED, FormatWatch::verdict(new FetchedMail(self::mail('a@shop.de', 'Hallo'), FetchOutcome::Failed, 'shop', null, 'boom')));
    }

    public function testAnOrderMailNoReaderKnowsIsReported(): void
    {
        $mail = self::mail('service@notebooksbilliger.de', 'Ihre Bestellung bei NBB ist eingegangen und wird geprüft');

        self::assertSame(FormatWatch::NO_READER, FormatWatch::verdict(new FetchedMail($mail, FetchOutcome::Unrecognised)));
    }

    public function testNewslettersAndCarrierNoticesAreNot(): void
    {
        self::assertNull(FormatWatch::verdict(new FetchedMail(self::mail('news@shop.de', '18€ Gutschein für Ihre Treue!'), FetchOutcome::Unrecognised)));
        self::assertNull(FormatWatch::verdict(new FetchedMail(self::mail('x@dhl.de', 'Ihre Bestellung kommt heute'), FetchOutcome::Unrecognised)));
    }

    public function testAnOrderWithNothingReadIsReported(): void
    {
        $empty = new OrderProposal('Shop', '', ProposalKind::Ordered);
        $read = new OrderProposal('Shop', 'A-1', ProposalKind::Ordered, total: '9.90');

        self::assertSame(FormatWatch::INCOMPLETE, FormatWatch::verdict(new FetchedMail(self::mail('a@shop.de', 'x'), FetchOutcome::Proposed, 'shop', $empty)));
        self::assertNull(FormatWatch::verdict(new FetchedMail(self::mail('a@shop.de', 'x'), FetchOutcome::Proposed, 'shop', $read)));
    }

    private static function mail(string $from, string $subject): MailMessage
    {
        return (new MimeParser())->parse(1, "From: $from\r\nSubject: $subject\r\nContent-Type: text/plain\r\n\r\nText\r\n");
    }
}
