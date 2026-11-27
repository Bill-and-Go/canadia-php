<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

/**
 * Where a login's gateway token (a JWT) is kept between calls (`CanadiaTokenStore` in
 * `@bill-and-go/canadia`). The default keeps it in memory for
 * the client's life; a PHP app that makes a new client per request can keep it in its cache
 * instead (Redis, APCu, a table), so it signs in once per token, not once per request.
 * The token is a credential: keep it where the shop's secrets are kept.
 */
interface CanadiaTokenStore
{
    /** @return array{token: string, expiresAt: int}|null The kept token and when to stop using it (epoch ms), or null. */
    public function get(string $key): ?array;

    public function set(string $key, string $token, int $expiresAt): void;

    public function delete(string $key): void;
}
