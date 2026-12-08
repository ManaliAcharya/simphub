<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Model;

/** One call SimpHub made to TerminalHub, with TerminalHub's answer. See TerminalHubClient::logged(). */
class TerminalHubApiLog extends Model
{
    protected $table = 'terminalhub_api_logs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'request_headers'  => 'array',
            'request_body'     => 'array',
            'response_headers' => 'array',
            'response_status'  => 'integer',
            'duration_ms'      => 'integer',
        ];
    }

    public function succeeded(): bool
    {
        return $this->response_status !== null && $this->response_status >= 200 && $this->response_status < 300;
    }

    /** The response body, pretty-printed when it is JSON. */
    public function prettyResponse(): string
    {
        $decoded = json_decode((string) $this->response_body, true);

        return is_array($decoded)
            ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : (string) $this->response_body;
    }
}
