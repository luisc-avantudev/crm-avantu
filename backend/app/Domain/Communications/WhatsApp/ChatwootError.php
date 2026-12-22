<?php

namespace App\Domain\Communications\WhatsApp;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/** Chatwoot refused a request or did not answer. Rendered as JSON with a message in Spanish. */
final class ChatwootError extends RuntimeException
{
    /** @param int|null $upstreamStatus the HTTP status Chatwoot itself answered, when it answered */
    public function __construct(
        string $message,
        public readonly int $httpStatus = 502,
        ?Throwable $previous = null,
        public readonly ?int $upstreamStatus = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->httpStatus);
    }
}
