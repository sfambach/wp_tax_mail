<?php declare(strict_types=1);

namespace TaxMail\Tests\Core\Mailbox;

use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\Mail\MailMessage;
use Taxmod\Core\Import\Mail\MimeParser;
use TaxMail\Core\Mailbox\FolderPlan;
use TaxMail\Core\Mailbox\NonOrderSort;
use TaxMail\Core\Mailbox\PaymentReminder;
use TaxMail\Core\Mailbox\SortRules;

final class PaymentReminderTest extends TestCase
{
    public function testSubjectOrBodyMakesAReminder(): void
    {
        self::assertTrue(PaymentReminder::is(self::mail('Zahlungserinnerung zu Rechnung 4711', 'Hallo')));
        self::assertTrue(PaymentReminder::is(self::mail('ZAHLUNGS-ERINNERUNG', 'Hallo')));
        self::assertTrue(PaymentReminder::is(self::mail('Ihre Rechnung', 'Dies ist eine freundliche Zahlungserinnerung.')));
        self::assertTrue(PaymentReminder::is(self::mail('=?UTF-8?Q?Zahlungs_Erinnerung?=', 'Hallo')));
    }

    public function testHtmlBodyCounts(): void
    {
        $raw = "From: shop@example.de\r\nSubject: Ihre Rechnung\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p><b>Zahlungs</b>erinnerung</p>\r\n";

        self::assertTrue(PaymentReminder::is((new MimeParser())->parse(1, $raw)));
    }

    public function testHiddenHyphensDoNotHideIt(): void
    {
        $raw = "From: shop@example.de\r\nSubject: Ihre Rechnung\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Zahlungs&shy;erinnerung</p>\r\n";

        self::assertTrue(PaymentReminder::is((new MimeParser())->parse(1, $raw)));
        self::assertTrue(PaymentReminder::is(self::mail('Zahlungs' . "\u{2011}" . 'erinnerung', 'Hallo')));
        self::assertTrue(PaymentReminder::is(self::mail('Ihre Rechnung', 'Zahlungs' . "\u{200B}" . 'erinnerung')));
    }

    public function testOtherMailIsNone(): void
    {
        self::assertFalse(PaymentReminder::is(self::mail('Zahlung erhalten', 'Danke für Ihre Zahlung.')));
    }

    public function testReminderStaysInInboxBeforeRulesAndDiscarding(): void
    {
        $sort = new NonOrderSort(SortRules::fromText('shop@example.de | | Verworfen'), new FolderPlan());
        $reminder = self::mail('Zahlungserinnerung', 'Bitte zahlen');

        self::assertNull($sort->target($reminder, true, 'Taxmod/Nicht erkannt'));
        self::assertSame('Taxmod/Verworfen', $sort->target(self::mail('Newsletter', 'Angebote'), false, null));
    }

    private static function mail(string $subject, string $body): MailMessage
    {
        return (new MimeParser())->parse(1, "From: Shop <shop@example.de>\r\nSubject: $subject\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n");
    }
}
