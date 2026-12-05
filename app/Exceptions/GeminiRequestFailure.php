<?php

namespace App\Exceptions;

/** Retain only safe transport facts. The original request, response and key stay private. */
final class GeminiRequestFailure extends StudioProviderException
{
    public function __construct(public readonly ?int $httpStatus, public readonly bool $schemaRejected = false)
    {
        $message = match ($httpStatus) {
            null => 'Gemini photo type detection could not be reached. Retry to resume saved editing progress.',
            401, 402, 403, 429 => 'Gemini photo type detection is unavailable. Ask an administrator to check the Gemini API key, billing and usage limits. Saved editing progress is retained.',
            default => 'Gemini photo type detection could not finish. Retry to resume saved editing progress.',
        };
        parent::__construct($message, $httpStatus === null);
    }
}
