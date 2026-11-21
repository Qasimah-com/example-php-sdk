<?php

declare(strict_types=1);

namespace QasimhaDemo;

use DateTimeImmutable;
use DateTimeZone;

final class Log
{
    /** @param array<string, mixed> $fields */
    public static function write(string $level, string $message, array $fields = []): void
    {
        $at = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
        $line = json_encode(
            ['at' => $at, 'level' => $level, 'message' => $message] + $fields,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        file_put_contents('php://stderr', $line . "\n");
    }
}
