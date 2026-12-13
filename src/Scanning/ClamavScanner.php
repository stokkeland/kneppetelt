<?php

declare(strict_types=1);

namespace Kneppetelt\Scanning;

/**
 * Talks to clamd (package clamav-daemon) over its socket with the INSTREAM
 * command: the file's bytes are sent to clamd, so clamd needs no access to
 * the storage, and scanning works the same for local and Azure storage.
 *
 * Socket examples: "unix:///var/run/clamav/clamd.ctl", "tcp://127.0.0.1:3310".
 * Protocol: https://linux.die.net/man/8/clamd ("INSTREAM").
 */
class ClamavScanner
{
    /** Size of each chunk sent to clamd. */
    private const CHUNK = 1024 * 1024;

    public function __construct(
        private readonly string $socket,
        private readonly int $timeoutSeconds = 120,
    ) {
    }

    /** True if clamd answers PING. */
    public function ping(): bool
    {
        try {
            return $this->command('zPING') === 'PONG';
        } catch (ScanException) {
            return false;
        }
    }

    /** clamd's version string, including the signature database date. */
    public function version(): string
    {
        return $this->command('zVERSION');
    }

    /**
     * Scans the bytes read from $in.
     *
     * @param resource $in
     * @return array{infected: bool, detail: string} detail is the signature name when infected
     */
    public function scanStream($in): array
    {
        $conn = $this->connect();
        try {
            $this->write($conn, "zINSTREAM\0");
            while (!feof($in)) {
                $data = fread($in, self::CHUNK);
                if ($data === false) {
                    throw new ScanException('Cannot read the file being scanned.');
                }
                if ($data === '') {
                    continue;
                }
                $this->write($conn, pack('N', strlen($data)) . $data);
            }
            $this->write($conn, pack('N', 0));

            return self::parseResult($this->readReply($conn));
        } finally {
            fclose($conn);
        }
    }

    /** @return array{infected: bool, detail: string} */
    public function scanFile(string $path): array
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new ScanException('Cannot open the file to scan.');
        }
        try {
            return $this->scanStream($in);
        } finally {
            fclose($in);
        }
    }

    /**
     * Interprets clamd's INSTREAM reply: "stream: OK", "stream: <name> FOUND",
     * or an error such as "INSTREAM size limit exceeded. ERROR".
     *
     * @return array{infected: bool, detail: string}
     */
    public static function parseResult(string $reply): array
    {
        $reply = trim($reply, "\0\r\n ");
        if (preg_match('/^stream: OK$/', $reply) === 1) {
            return ['infected' => false, 'detail' => 'OK'];
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m) === 1) {
            return ['infected' => true, 'detail' => mb_substr($m[1], 0, 200)];
        }

        throw new ScanException('clamd: ' . ($reply === '' ? 'no answer' : mb_substr($reply, 0, 200)));
    }

    private function command(string $command): string
    {
        $conn = $this->connect();
        try {
            $this->write($conn, $command . "\0");

            return trim($this->readReply($conn), "\0\r\n ");
        } finally {
            fclose($conn);
        }
    }

    /** @return resource */
    private function connect()
    {
        $conn = @stream_socket_client($this->socket, $errno, $error, 5);
        if ($conn === false) {
            throw new ScanException("Cannot connect to clamd at {$this->socket}: {$error}");
        }
        stream_set_timeout($conn, $this->timeoutSeconds);

        return $conn;
    }

    /** @param resource $conn */
    private function write($conn, string $data): void
    {
        for ($written = 0; $written < strlen($data); $written += $n) {
            $n = fwrite($conn, substr($data, $written));
            if ($n === false || $n === 0) {
                // clamd closes the connection when a stream exceeds StreamMaxLength.
                throw new ScanException('clamd closed the connection (file larger than its StreamMaxLength?).');
            }
        }
    }

    /** @param resource $conn */
    private function readReply($conn): string
    {
        $reply = '';
        while (!feof($conn)) {
            $data = fread($conn, 4096);
            if ($data === false || ($data === '' && stream_get_meta_data($conn)['timed_out'])) {
                throw new ScanException('clamd did not answer in time.');
            }
            $reply .= $data;
            if (str_contains($reply, "\0")) {
                break;
            }
        }

        return $reply;
    }
}
