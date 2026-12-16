<?php

declare(strict_types=1);

namespace MediaMaven\MailsWp\Tests;

use MediaMaven\Mails\CurlExecutor;
use MediaMaven\Mails\CurlResponse;

/** Replays queued outcomes in order (the last one repeats) and records every request it receives. */
final class ScriptedExecutor implements CurlExecutor
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @param list<CurlResponse|\Throwable> $outcomes */
    public function __construct(private array $outcomes) {}

    public static function json(array $body, int $status = 200): CurlResponse
    {
        return new CurlResponse($status, [], json_encode($body, JSON_THROW_ON_ERROR));
    }

    public static function apiError(string $code, int $status): CurlResponse
    {
        return self::json(['error' => ['code' => $code, 'message' => "$code happened"]], $status);
    }

    public function execute(string $method, string $url, array $headers, ?string $body): CurlResponse
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        $outcome = count($this->outcomes) > 1 ? array_shift($this->outcomes) : $this->outcomes[0];
        if ($outcome instanceof \Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    public function bodyOf(int $index): array
    {
        return json_decode($this->requests[$index]['body'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
    }
}
