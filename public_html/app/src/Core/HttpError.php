<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/** Error with stable machine code + Hindi and English user messages. */
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, public readonly string $hi, string $en = '', public readonly array $extra = [])
    {
        parent::__construct($en !== '' ? $en : $errorCode);
    }
    public static function forbidden(string $code = 'forbidden'): self { return new self(403, $code, 'आपको यह करने की अनुमति नहीं है।', 'You are not allowed to do this.'); }
    public static function notFound(string $what = 'record'): self { return new self(404, 'not_found', 'रिकॉर्ड नहीं मिला।', "$what not found"); }
    public static function bad(string $code, string $hi, string $en, array $extra = []): self { return new self(422, $code, $hi, $en, $extra); }
    public static function conflict(string $code, string $hi, string $en, array $extra = []): self { return new self(409, $code, $hi, $en, $extra); }
}
