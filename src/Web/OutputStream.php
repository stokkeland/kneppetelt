<?php

declare(strict_types=1);

namespace Kneppetelt\Web;

/**
 * A write-only stream to the browser ("kneppetelt-out://") that counts the
 * bytes sent and refuses further writes once the browser has disconnected.
 * Copying a file into it therefore stops early on an aborted download, for
 * local and Azure storage alike.
 *
 * @internal used by FileResponse
 */
final class OutputStream
{
    public static int $written = 0;

    /** @var resource|null set by PHP for stream wrappers */
    public $context;

    /** @return resource */
    public static function open()
    {
        if (!in_array('kneppetelt-out', stream_get_wrappers(), true)) {
            stream_wrapper_register('kneppetelt-out', self::class);
        }
        self::$written = 0;
        $stream = fopen('kneppetelt-out://browser', 'wb');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open the output stream.');
        }
        stream_set_write_buffer($stream, 0);

        return $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        if (connection_aborted()) {
            return 0;
        }
        echo $data;
        flush();
        self::$written += strlen($data);

        return strlen($data);
    }

    /** Buffering options do not apply: every write goes straight out. */
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_flush(): bool
    {
        flush();

        return true;
    }

    public function stream_close(): void
    {
    }

    public function stream_eof(): bool
    {
        return false;
    }
}
