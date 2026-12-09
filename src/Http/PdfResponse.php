<?php
declare(strict_types=1);
namespace Customs\Http;

/** PDF built in memory and shown inline (preview in the browser, «Скачать» via the download attribute). */
final class PdfResponse
{
    public function __construct(public readonly string $bytes, public readonly string $name) {}
    public function send(): void
    {
        // The preview iframe of the «Декларация» step is same-origin; any other embedding stays forbidden.
        header("Content-Security-Policy: default-src 'self'; frame-ancestors 'self'; base-uri 'self'");
        header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="'.$this->name.'"');
        header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Content-Length: '.strlen($this->bytes));
        echo $this->bytes;
    }
}
