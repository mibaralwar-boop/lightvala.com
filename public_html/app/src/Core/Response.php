<?php
declare(strict_types=1);
namespace Lighthouse\Core;

final class Response
{
    public function __construct(public int $status, public array $body, public array $headers = [], public ?string $rawFile = null) {}
    public static function ok(array $data, int $status = 200): self { return new self($status, ['ok' => true, 'data' => $data]); }
    public static function error(HttpError $e): self
    {
        return new self($e->status, ['ok' => false, 'error' => ['code' => $e->errorCode, 'message_hi' => $e->hi, 'message_en' => $e->getMessage()] + $e->extra]);
    }
    public function send(): void
    {
        http_response_code($this->status);
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        foreach ($this->headers as $k => $v) header("$k: $v");
        if ($this->rawFile !== null) { readfile($this->rawFile); return; }
        header('Content-Type: application/json; charset=utf-8');
        echo Util::json($this->body);
    }
}
