<?php declare(strict_types=1);

namespace TaxMail\Core\Imap;

/**
 * The few IMAP commands the import needs (RFC 9051 / 3501): log in, list and create folders, find new mails by UID,
 * fetch one without marking it read, move it.
 *
 * ```mermaid
 * flowchart LR
 *   C["command()"] -->|"A7 UID FETCH …"| S["server"]
 *   S -->|"* untagged … {n} literal"| C
 *   S -->|"A7 OK / NO / BAD"| C
 * ```
 *
 * Every command waits for its own tagged answer; untagged lines before it are collected with their literals
 * inlined in order, which is all the parsing below relies on.
 */
final class ImapClient
{
    private int $tagCounter = 0;

    /** @var list<string>|null */
    private ?array $capabilities = null;

    private ?string $delimiter = null;

    public function __construct(private readonly ImapStream $stream)
    {
        $greeting = $this->stream->readLine();

        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            throw new ImapException('unexpected greeting: ' . $greeting);
        }
    }

    public function login(string $user, string $password): void
    {
        $this->command('LOGIN ' . self::quote($user) . ' ' . self::quote($password));
        $this->capabilities = null;
    }

    /** @return list<string> upper-case capability names */
    public function capabilities(): array
    {
        if ($this->capabilities === null) {
            $this->capabilities = [];

            foreach ($this->command('CAPABILITY') as $response) {
                if (str_starts_with(strtoupper($response->text), 'CAPABILITY ')) {
                    $names = preg_split('/\s+/', trim(substr($response->text, 11))) ?: [];
                    $this->capabilities = array_values(array_map('strtoupper', $names));
                }
            }
        }

        return $this->capabilities;
    }

    public function canMove(): bool
    {
        $capabilities = $this->capabilities();

        return in_array('MOVE', $capabilities, true) || in_array('UIDPLUS', $capabilities, true);
    }

    /** The server's hierarchy separator, so «Taxmod/Importiert» becomes «Taxmod.Importiert» where the server wants dots. */
    public function delimiter(): string
    {
        if ($this->delimiter === null) {
            $this->delimiter = '/';

            foreach ($this->command('LIST "" ""') as $response) {
                if (preg_match('/^LIST \([^)]*\) "(.)"/i', $response->text, $match) === 1) {
                    $this->delimiter = $match[1];
                }
            }
        }

        return $this->delimiter;
    }

    /** @return list<string> folder names, decoded to UTF-8 */
    public function folders(): array
    {
        $names = [];

        foreach ($this->command('LIST "" "*"') as $response) {
            if (preg_match('/^LIST \([^)]*\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (.*)$/i', $response->text, $match) !== 1) {
                continue;
            }

            $name = $response->literals !== [] ? $response->literals[0] : self::unquote($match[1]);
            $names[] = self::decodeFolderName($name);
        }

        return $names;
    }

    public function createFolder(string $name): void
    {
        $this->command('CREATE ' . self::quote(self::encodeFolderName($name)));
    }

    /**
     * UIDs of the mails in the selected folder whose header or body contains $text — the server searches, so a single
     * order can be found among thousands of mails without fetching them.
     *
     * @return list<int>
     */
    public function uidsContaining(string $text): array
    {
        // Review 30.12.2026: a word with umlauts («Bestätigung») needs the charset named, or the server may refuse or miss it.
        return $this->uidsWhere((preg_match('/[^\x20-\x7e]/', $text) === 1 ? 'CHARSET UTF-8 ' : '') . 'TEXT ' . self::quote($text));
    }

    /**
     * UIDs of the mails in the selected folder whose «From» contains $sender, oldest first.
     *
     * @return list<int>
     */
    public function uidsFrom(string $sender): array
    {
        return $this->uidsWhere('FROM ' . self::quote($sender));
    }

    /**
     * UIDs of the mails in the selected folder whose «Subject» contains $text, oldest first.
     *
     * @return list<int>
     */
    public function uidsWithSubject(string $text): array
    {
        return $this->uidsWhere('SUBJECT ' . self::quote($text));
    }

    /** @return list<int> */
    private function uidsWhere(string $criterion): array
    {
        $uids = [];

        foreach ($this->command('UID SEARCH ' . $criterion) as $response) {
            if (str_starts_with(strtoupper($response->text), 'SEARCH')) {
                foreach (preg_split('/\s+/', trim(substr($response->text, 6))) ?: [] as $uid) {
                    if ($uid !== '') {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }

        sort($uids);

        return $uids;
    }

    /** Mail programs list only subscribed folders; without this the Taxmod folders stay invisible there. */
    public function subscribe(string $name): void
    {
        $this->command('SUBSCRIBE ' . self::quote(self::encodeFolderName($name)));
    }

    public function select(string $folder): MailboxStatus
    {
        $count = 0;
        $uidValidity = 0;
        $uidNext = 0;

        foreach ($this->command('SELECT ' . self::quote(self::encodeFolderName($folder))) as $response) {
            if (preg_match('/^(\d+) EXISTS$/i', $response->text, $match) === 1) {
                $count = (int) $match[1];
            } elseif (preg_match('/UIDVALIDITY (\d+)/i', $response->text, $match) === 1) {
                $uidValidity = (int) $match[1];
            } elseif (preg_match('/UIDNEXT (\d+)/i', $response->text, $match) === 1) {
                $uidNext = (int) $match[1];
            }
        }

        return new MailboxStatus($count, $uidValidity, $uidNext);
    }

    /**
     * UIDs above the last one seen, ascending.
     *
     * @return list<int>
     */
    public function uidsAfter(int $lastSeenUid): array
    {
        $uids = [];

        foreach ($this->command(sprintf('UID SEARCH UID %d:*', $lastSeenUid + 1)) as $response) {
            if (str_starts_with(strtoupper($response->text), 'SEARCH')) {
                foreach (preg_split('/\s+/', trim(substr($response->text, 6))) ?: [] as $uid) {
                    // «n:*» always matches the highest UID, even when it is below n.
                    if ($uid !== '' && (int) $uid > $lastSeenUid) {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }

        sort($uids);

        return $uids;
    }

    /** Finds a mail again after the server renumbered its UIDs (UIDVALIDITY changed); null when it is gone. */
    public function uidByMessageId(string $messageId): ?int
    {
        foreach ($this->command('UID SEARCH HEADER Message-ID ' . self::quote($messageId)) as $response) {
            if (preg_match('/^SEARCH (\d+)/i', $response->text, $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
    }

    /** Order text sits at the start; a scanned invoice or photo attached behind it must not exhaust the memory limit. */
    private const MAX_MAIL_BYTES = 2_000_000;

    /** The mail as the server stores it, up to MAX_MAIL_BYTES; PEEK keeps it unread. */
    public function fetchRaw(int $uid): string
    {
        foreach ($this->command(sprintf('UID FETCH %d (BODY.PEEK[]<0.%d>)', $uid, self::MAX_MAIL_BYTES)) as $response) {
            if ($response->literals !== [] && preg_match('/^\d+ FETCH /i', $response->text) === 1) {
                return $response->literals[0];
            }
        }

        throw new ImapException(sprintf('mail with UID %d not found', $uid));
    }

    /**
     * The «From» header of every mail in the selected folder, in one command: enough to count senders among thousands
     * of mails without fetching a single body.
     *
     * @return list<string> raw header blocks
     */
    public function fromHeaders(): array
    {
        $headers = [];

        foreach ($this->command('UID FETCH 1:* (BODY.PEEK[HEADER.FIELDS (FROM)])') as $response) {
            if ($response->literals !== [] && preg_match('/^\d+ FETCH /i', $response->text) === 1) {
                $headers[] = $response->literals[0];
            }
        }

        return $headers;
    }

    /**
     * «From», «Subject» and «Date» of the newest $max mails in the selected folder, newest first — for a report that
     * names mails without fetching a body.
     *
     * @return list<string> raw header blocks
     */
    public function newestHeaders(int $max): array
    {
        $uids = array_slice($this->uidsAfter(0), -$max);

        if ($uids === []) {
            return [];
        }

        $headers = [];

        foreach ($this->command(sprintf('UID FETCH %s (BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE)])', implode(',', $uids))) as $response) {
            if ($response->literals !== [] && preg_match('/^\d+ FETCH /i', $response->text) === 1) {
                $headers[] = $response->literals[0];
            }
        }

        return array_reverse($headers);
    }

    /**
     * Stage 2.0 item 50: «From», «Subject» and «Date» of the newest $max mails in the selected folder by their UID, newest
     * first — for the mailbox page, which moves and downloads a mail by its UID. Headers only: nothing is marked read.
     *
     * @return array<int, string> uid → raw header block
     */
    public function newestHeadersByUid(int $max): array
    {
        return $this->headersByUid(array_slice($this->uidsAfter(0), -$max));
    }

    /**
     * «From», «Subject», «Date» and «Message-ID» of these mails of the selected folder, newest first — for the mailbox page
     * (Stefan 30.12.2026: which order a mail belongs to is found by its Message-ID). Headers only: nothing is marked read.
     *
     * @param list<int> $uids
     * @return array<int, string> uid → raw header block
     */
    public function headersByUid(array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        $headers = [];

        foreach ($this->command(sprintf('UID FETCH %s (BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)])', implode(',', array_map('intval', $uids)))) as $response) {
            if ($response->literals !== [] && preg_match('/^\d+ FETCH \(.*?\bUID (\d+)/i', $response->text, $match) === 1) {
                $headers[(int) $match[1]] = $response->literals[0];
            }
        }

        krsort($headers);

        return $headers;
    }

    public function move(int $uid, string $folder): void
    {
        $target = self::quote(self::encodeFolderName($folder));

        if (in_array('MOVE', $this->capabilities(), true)) {
            $this->command(sprintf('UID MOVE %d %s', $uid, $target));

            return;
        }

        // A plain EXPUNGE would also remove every other mail somebody flagged \Deleted, so without UIDPLUS: refuse.
        if (! in_array('UIDPLUS', $this->capabilities(), true)) {
            throw new ImapException('server supports neither MOVE nor UIDPLUS');
        }

        $this->command(sprintf('UID COPY %d %s', $uid, $target));
        $this->command(sprintf('UID STORE %d +FLAGS.SILENT (\\Deleted)', $uid));
        $this->command(sprintf('UID EXPUNGE %d', $uid));
    }

    public function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } finally {
            $this->stream->close();
        }
    }

    /** @return list<UntaggedResponse> */
    private function command(string $command): array
    {
        $tag = 'A' . (++$this->tagCounter);
        $this->stream->writeLine($tag . ' ' . $command);

        $responses = [];

        while (true) {
            [$line, $literals] = $this->readLogicalLine();

            if (str_starts_with($line, '* ')) {
                $responses[] = new UntaggedResponse(substr($line, 2), $literals);
                continue;
            }

            if (str_starts_with($line, $tag . ' ')) {
                $status = substr($line, strlen($tag) + 1);

                if (strncasecmp($status, 'OK', 2) !== 0) {
                    // The LOGIN line carries the password; name the verb only.
                    throw new ImapException(strtok($command, ' ') . ' refused: ' . $status);
                }

                return $responses;
            }

            // Continuation requests («+ …») are not used by any command here; anything else is noise.
        }
    }

    /** @return array{0: string, 1: list<string>} the line with literals cut out, and the literals in order */
    private function readLogicalLine(): array
    {
        $line = '';
        $literals = [];

        while (true) {
            $part = $this->stream->readLine();

            if (preg_match('/\{(\d+)\}$/', $part, $match) !== 1) {
                return [$line . $part, $literals];
            }

            $line .= substr($part, 0, -strlen($match[0]));
            $literals[] = $this->stream->readBytes((int) $match[1]);
        }
    }

    private static function quote(string $value): string
    {
        if (preg_match('/[\r\n\x00]/', $value) === 1) {
            throw new ImapException('line breaks are not allowed in an IMAP string');
        }

        return '"' . addcslashes($value, '"\\') . '"';
    }

    private static function unquote(string $value): string
    {
        if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return stripcslashes(substr($value, 1, -1));
        }

        return $value;
    }

    private static function encodeFolderName(string $name): string
    {
        return mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8');
    }

    private static function decodeFolderName(string $name): string
    {
        return mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
    }
}
