<?php

namespace Modules\Inbound\Services\PartnerApi;

use RuntimeException;

/** A refused Public API request: becomes {"error": {code, message, details}} with $status. */
class PartnerApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
