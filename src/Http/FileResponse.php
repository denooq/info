<?php
declare(strict_types=1);

namespace Customs\Http;

/** A stored source document opened from the source window: PDF and images inline, spreadsheets as a download. */
final class FileResponse
{
    private const INLINE = ['application/pdf', 'image/jpeg', 'image/png'];

    public function __construct(public readonly string $path, public readonly string $mime, public readonly string $name) {}

    public function send(): void
    {
        $inline = in_array($this->mime, self::INLINE, true);
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $this->name) ?: 'document';
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'");
        header('Content-Type: ' . ($inline ? $this->mime : 'application/octet-stream'));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($this->name));
        header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff'); header('Content-Length: ' . (string)filesize($this->path));
        readfile($this->path);
    }
}
