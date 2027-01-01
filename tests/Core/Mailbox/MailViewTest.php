<?php declare(strict_types=1);

namespace TaxMail\Tests\Core\Mailbox;

use PHPUnit\Framework\TestCase;
use TaxMail\Core\Mailbox\MailView;

final class MailViewTest extends TestCase
{
    public function testScriptsFormsAndEventsAreTakenOut(): void
    {
        $clean = MailView::clean('<p onclick="x()">Hallo</p><script>alert(1)</script><form action="https://evil"><input name="a"></form>'
            . '<iframe src="https://evil"></iframe><a href="javascript:alert(1)">Link</a><img src=x onerror=alert(1)><svg><script>1</script></svg>');

        self::assertStringNotContainsStringIgnoringCase('script', $clean);
        self::assertStringNotContainsStringIgnoringCase('onclick', $clean);
        self::assertStringNotContainsStringIgnoringCase('onerror', $clean);
        self::assertStringNotContainsStringIgnoringCase('<form', $clean);
        self::assertStringNotContainsStringIgnoringCase('<iframe', $clean);
        self::assertStringNotContainsStringIgnoringCase('javascript:', $clean);
        self::assertStringContainsString('<p>Hallo</p>', $clean);
        self::assertStringContainsString('>Link</a>', $clean);
    }

    public function testFrameBlocksWebPicturesUntilAsked(): void
    {
        $closed = MailView::frame('<img src="https://shop.example/pixel.gif">', false);
        $open   = MailView::frame('<img src="https://shop.example/pixel.gif">', true);

        self::assertStringContainsString("img-src data: cid:;", $closed);
        self::assertStringContainsString("img-src data: cid: https: http:;", $open);
        self::assertStringContainsString("default-src 'none'", $closed);
        self::assertStringContainsString('<base target="_blank">', $closed);
        // The policy stands before the mail's markup, so a mail's own head cannot come first.
        self::assertLessThan(strpos($closed, 'pixel.gif'), strpos($closed, 'Content-Security-Policy'));
    }

    public function testMailsOwnBaseAndMetaGo(): void
    {
        $frame = MailView::frame('<html><head><base href="https://evil/"><meta http-equiv="refresh" content="0;url=https://evil"></head><body>Hi</body></html>', false);

        self::assertStringNotContainsString('https://evil', $frame);
        self::assertSame(1, substr_count($frame, '<base'));
    }

    public function testRemotePicturesAreCounted(): void
    {
        self::assertSame(3, MailView::remoteImages('<img src="https://a/1.png"><td background="http://b/2.gif"><div style="background:url(\'https://c/3.png\')">'));
        self::assertSame(0, MailView::remoteImages('<img src="cid:logo"><img src="data:image/png;base64,AAAA">'));
    }

    public function testHeadersUnfoldedAndDecoded(): void
    {
        $raw     = "From: =?UTF-8?Q?J=C3=BCrgen?= <j@example.de>\r\nSubject: Eine\r\n lange Zeile\r\nTo: einkauf@fambach.net\r\n\r\nBody: nicht mit";
        $headers = MailView::headers($raw);

        self::assertSame([['From', 'Jürgen <j@example.de>'], ['Subject', 'Eine lange Zeile'], ['To', 'einkauf@fambach.net']], $headers);
        self::assertSame('einkauf@fambach.net', MailView::header($headers, 'to'));
        self::assertSame('', MailView::header($headers, 'Cc'));
    }

    public function testNeighboursFollowTheListNewestFirst(): void
    {
        self::assertSame(['newer' => 12, 'older' => 7], MailView::neighbours([3, 7, 9, 12, 20], 9));
        self::assertSame(['newer' => null, 'older' => 12], MailView::neighbours([3, 7, 9, 12, 20], 20));
        self::assertSame(['newer' => 7, 'older' => null], MailView::neighbours([7, 3], 3));
        self::assertSame(['newer' => null, 'older' => null], MailView::neighbours([], 3));
    }
}
