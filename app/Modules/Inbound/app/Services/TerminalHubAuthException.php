<?php

namespace Modules\Inbound\Services;

use RuntimeException;

/** TerminalHub would not issue an access token (wrong client id/secret, or its token endpoint failed). */
class TerminalHubAuthException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
