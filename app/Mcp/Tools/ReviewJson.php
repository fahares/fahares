<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Response;

/** The review tools answer in JSON a person can read: Persian as it is, not escaped. */
class ReviewJson
{
    public static function of(array $data): Response
    {
        return Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
