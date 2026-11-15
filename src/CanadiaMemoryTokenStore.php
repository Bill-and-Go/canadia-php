<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

/** Tokens in memory, for the client's life. The default `CanadiaTokenStore`. */
final class CanadiaMemoryTokenStore implements CanadiaTokenStore
{
    /** @var array<string, array{token: string, expiresAt: int}> */
    private array $tokens = [];

    public function get(string $key): ?array
    {
        return $this->tokens[$key] ?? null;
    }

    public function set(string $key, string $token, int $expiresAt): void
    {
        $this->tokens[$key] = ['token' => $token, 'expiresAt' => $expiresAt];
    }

    public function delete(string $key): void
    {
        unset($this->tokens[$key]);
    }
}
