<?php

namespace App\Domain\Communications\Bridge;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * Bridge refused a request or did not answer. Rendered as JSON with a message
 * in Spanish; validation errors from Bridge are passed on under `errors`.
 */
final class BridgeError extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(
        string $message,
        public readonly int $httpStatus = 502,
        public readonly array $errors = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $this->getMessage(),
            'errors' => $this->errors === [] ? null : $this->errors,
        ]), $this->httpStatus);
    }
}
