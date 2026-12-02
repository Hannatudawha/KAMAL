<?php
declare(strict_types=1);

namespace App\Core;

/** An error that maps directly to an HTTP status and a JSON error body. */
class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode = 'error',
        public readonly array $details = []
    ) {
        parent::__construct($message, $status);
    }

    public static function unauthenticated(): self
    {
        return new self(401, 'Please sign in to continue.', 'unauthenticated');
    }

    public static function forbidden(string $msg = 'You do not have permission to perform this action.'): self
    {
        return new self(403, $msg, 'forbidden');
    }

    public static function notFound(string $what = 'Resource'): self
    {
        return new self(404, "$what not found.", 'not_found');
    }

    public static function validation(array $errors): self
    {
        return new self(422, 'Please correct the highlighted fields.', 'validation_failed', $errors);
    }

    public static function conflict(string $msg): self
    {
        return new self(409, $msg, 'conflict');
    }
}
