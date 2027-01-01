<?php declare(strict_types=1);

namespace TaxMail\Core\Mailbox;

/**
 * Stefan 01.01.2027 («Jetzt für die Detailansicht»): what the mailbox's detail view needs from a raw mail, free of WordPress —
 * the mail's HTML as a closed document for a sandboxed frame, whether it asks for pictures from the web, and its header lines.
 *
 * A stranger wrote the HTML. It is shown in an `<iframe sandbox srcdoc>` without scripts and without the page's origin, and the
 * document carries its own Content-Security-Policy: no script, no form, no request to any server — pictures from the web only
 * when he asks for them (they tell the sender that the mail was opened). The tags that could act are taken out besides, so a
 * browser that ignores one guard still meets the other.
 *
 * ```mermaid
 * flowchart LR
 *   H["mail HTML"] --> S["strip script, iframe, form, base, meta, on…"] --> D["own head: CSP + base target _blank"] --> F["iframe sandbox srcdoc"]
 * ```
 */
final class MailView
{
    /** Tags taken out with their content. */
    private const DROPPED_WITH_CONTENT = ['script', 'iframe', 'object', 'embed', 'applet', 'frameset', 'noscript', 'template', 'svg', 'math'];

    /** Tags taken out, their content kept. */
    private const DROPPED = ['base', 'meta', 'link', 'form', 'frame', 'input', 'button', 'select', 'textarea'];

    /**
     * The mail's HTML as a whole document for `srcdoc`: own head first (policy, links open outside), the mail's markup after it.
     */
    public static function frame(string $html, bool $remote): string
    {
        $images = "data: cid:" . ($remote ? ' https: http:' : '');
        $policy = "default-src 'none'; style-src 'unsafe-inline'; img-src {$images}; font-src data:; form-action 'none'; base-uri 'none'";

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta http-equiv="Content-Security-Policy" content="' . $policy . '">'
            . '<meta name="referrer" content="no-referrer"><base target="_blank">'
            . '<style>body{margin:8px;font-family:sans-serif;overflow-wrap:anywhere}img{max-width:100%;height:auto}</style>'
            . '</head><body>' . self::clean($html) . '</body></html>';
    }

    /** The markup without the tags that act, without event attributes and without «javascript:» addresses. */
    public static function clean(string $html): string
    {
        $html = preg_replace('~<!--.*?-->~s', '', $html) ?? '';
        $html = preg_replace('~<(' . implode('|', self::DROPPED_WITH_CONTENT) . ')\b.*?</\1\s*>~is', '', $html) ?? '';
        // An opening tag whose closing tag is missing goes on its own.
        $html = preg_replace('~</?(?:' . implode('|', [...self::DROPPED_WITH_CONTENT, ...self::DROPPED]) . ')\b[^>]*>~i', '', $html) ?? '';
        $html = preg_replace('~\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html) ?? '';
        $html = preg_replace('~\b(href|src|action|formaction|background)\s*=\s*(["\']?)\s*(?:javascript|vbscript|data\s*:\s*text/html)[^"\'>\s]*\2~i', '$1="#"', $html) ?? '';

        return $html;
    }

    /** How many pictures the HTML would load from the web (img src, background, CSS url()). */
    public static function remoteImages(string $html): int
    {
        $tags = preg_match_all('~<img\b[^>]*\bsrc\s*=\s*["\']?\s*https?://~i', $html);
        $back = preg_match_all('~\bbackground\s*=\s*["\']?\s*https?://~i', $html);
        $css  = preg_match_all('~url\(\s*["\']?\s*https?://~i', $html);

        return (int) $tags + (int) $back + (int) $css;
    }

    /**
     * The neighbours of a mail in its folder as the list shows it, newest first: «newer» the row above, «older» the row below.
     *
     * @param list<int> $uids the folder's UIDs, any order
     * @return array{newer: int|null, older: int|null}
     */
    public static function neighbours(array $uids, int $uid): array
    {
        $newer = null;
        $older = null;

        foreach ($uids as $other) {
            if ($other > $uid && ($newer === null || $other < $newer)) {
                $newer = $other;
            } elseif ($other < $uid && ($older === null || $other > $older)) {
                $older = $other;
            }
        }

        return ['newer' => $newer, 'older' => $older];
    }

    /**
     * The mail's own header lines, unfolded, in their order; encoded words (RFC 2047) readable.
     *
     * @return list<array{0: string, 1: string}> name, value
     */
    public static function headers(string $raw): array
    {
        $raw  = str_replace("\r\n", "\n", $raw);
        $end  = strpos($raw, "\n\n");
        $head = preg_replace("/\n[ \t]+/", ' ', $end === false ? $raw : substr($raw, 0, $end)) ?? '';
        $out  = [];

        foreach (explode("\n", $head) as $line) {
            $colon = strpos($line, ':');

            if ($colon === false || $colon === 0) {
                continue;
            }

            $out[] = [trim(substr($line, 0, $colon)), self::decode(trim(substr($line, $colon + 1)))];
        }

        return $out;
    }

    /**
     * The first value of a header, case ignored; '' when the mail has none.
     *
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function header(array $headers, string $name): string
    {
        foreach ($headers as [$key, $value]) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return '';
    }

    private static function decode(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return $value;
        }

        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return $decoded === false ? $value : $decoded;
    }
}
