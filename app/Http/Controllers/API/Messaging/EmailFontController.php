<?php

namespace App\Http\Controllers\API\Messaging;

use App\Services\Messaging\EmailHandwriting;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class EmailFontController
{
    /** Public, licensed fonts for inboxes and the sandboxed email preview. */
    public function __invoke(string $font): BinaryFileResponse
    {
        abort_unless(in_array($font, array_column(EmailHandwriting::FONTS, 'asset'), true), 404);

        return response()->file(resource_path("fonts/email/{$font}.woff2"), [
            'Content-Type' => 'font/woff2',
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }
}
