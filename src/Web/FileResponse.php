<?php

declare(strict_types=1);

namespace Kneppetelt\Web;

use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Item;

/**
 * A file download response, shared by the staff browser and share links:
 * HTTP Range support, a safe content type, always an attachment, and a
 * sandbox CSP. The body is streamed, never held in memory.
 */
final class FileResponse
{
    /**
     * Content types sent as-is. Anything else (HTML, SVG, scripts...) goes out
     * as application/octet-stream.
     */
    private const SAFE_TYPES = [
        'application/pdf', 'application/zip', 'application/x-7z-compressed', 'application/gzip', 'application/x-tar',
        'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet',
        'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/tiff', 'image/heic',
        'text/plain', 'text/csv', 'audio/mpeg', 'video/mp4', 'video/quicktime',
    ];

    /**
     * Builds the response. $onStart is called before streaming a request that
     * starts at byte 0 and covers the whole file (a new download, not a resume);
     * it may throw to refuse. $onFinish(bool $completed, int $bytes) runs after
     * the stream, also when the browser disconnects part way.
     *
     * @param (callable(): void)|null $onStart
     * @param (callable(bool, int): void)|null $onFinish
     */
    public static function build(Request $request, FileService $files, Item $item, ?callable $onStart = null, ?callable $onFinish = null): Response
    {
        $size = $item->size;
        $offset = 0;
        $length = $size;
        $status = 200;
        $headers = [
            'Content-Type' => in_array($item->mimeType, self::SAFE_TYPES, true) ? (string) $item->mimeType : 'application/octet-stream',
            'Content-Disposition' => self::disposition($item->name),
            'Accept-Ranges' => 'bytes',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Last-Modified' => gmdate('D, d M Y H:i:s', (int) strtotime($item->updatedAt . ' UTC')) . ' GMT',
        ];
        if ($item->sha256 !== null) {
            $headers['ETag'] = '"' . $item->sha256 . '"';
        }

        $range = $request->header('Range');
        $ifRange = $request->header('If-Range');
        if ($range !== null && ($ifRange === null || $ifRange === ($headers['ETag'] ?? null))) {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
                return new Response('', 416, ['Content-Range' => "bytes */{$size}"]);
            }
            if ($m[1] === '') {
                $offset = max(0, $size - (int) $m[2]); // the last N bytes
                $end = $size - 1;
            } else {
                $offset = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($offset >= $size || $end < $offset) {
                return new Response('', 416, ['Content-Range' => "bytes */{$size}"]);
            }
            $length = $end - $offset + 1;
            $status = 206;
            $headers['Content-Range'] = "bytes {$offset}-{$end}/{$size}";
        }
        $headers['Content-Length'] = (string) $length;

        $isNewDownload = $offset === 0 && $length === $size && $request->method !== 'HEAD';
        if ($isNewDownload && $onStart !== null) {
            $onStart();
        }

        return Response::stream(static function () use ($files, $item, $offset, $length, $isNewDownload, $onFinish): void {
            // Keep running after a disconnect, so the outcome is recorded; the
            // output stream stops copying as soon as the browser is gone.
            ignore_user_abort(true);
            $out = OutputStream::open();
            $ok = true;
            try {
                $files->readTo($item, $out, $offset, $length);
            } catch (\Throwable) {
                $ok = false;
            } finally {
                fclose($out);
            }
            if ($isNewDownload && $onFinish !== null) {
                $onFinish($ok && !connection_aborted() && OutputStream::$written >= $length, OutputStream::$written);
            }
        }, $status, $headers);
    }

    /** RFC 6266 attachment header with an ASCII fallback and the UTF-8 name. */
    public static function disposition(string $name): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\;]/u', '_', $name) ?? 'download';

        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
