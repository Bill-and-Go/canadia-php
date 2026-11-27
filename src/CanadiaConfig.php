<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

/**
 * One shop's Canadia Bank merchant login. Passed in, never read from the environment. Never log it.
 * The PHP twin of `CanadiaConfig` in `@bill-and-go/canadia`, with the same keys.
 */
final class CanadiaConfig
{
    /**
     * @param string                                $username  The merchant's login.
     * @param string                                $password  Its password.
     * @param string                                $apiKey    The merchant's hash key: what every request's `hash` is made with.
     * @param bool                                  $sandbox   Canadia's sandbox: calls go to `CanadiaClient::SANDBOX_URL`, paid with test money.
     * @param string|null                           $baseUrl   Another base URL than Canadia's own (a proxy, a test server). Wins over `sandbox`.
     * @param int                                   $timeoutMs How long one call may take, in milliseconds (the default Guzzle client only).
     * @param (\Closure(): \DateTimeInterface)|null $now       The clock: timestamps and token lifetimes read it. The system's unless given.
     * @param CanadiaTokenStore|null                $tokens    Where tokens are kept. A store of the client's own (in memory) unless given.
     * @param (\Closure(string): int)|null          $decimals  Minor units in a major unit, per money. Riel 0, dollars 2, anything else 2 unless given.
     * @param (\Closure(string, string): void)|null $log       Told what happened (`info`, `warn` or `error`, then the words), without a secret in it.
     */
    public function __construct(
        public readonly string $username,
        public readonly string $password,
        public readonly string $apiKey,
        public readonly bool $sandbox = false,
        public readonly ?string $baseUrl = null,
        public readonly int $timeoutMs = 8000,
        public readonly ?\Closure $now = null,
        public readonly ?CanadiaTokenStore $tokens = null,
        public readonly ?\Closure $decimals = null,
        public readonly ?\Closure $log = null,
    ) {
    }

    /**
     * The same from an array: `username`, `password`, `apiKey`, and optionally `sandbox`,
     * `baseUrl`, `timeoutMs`, `now`, `tokens`, `decimals`, `log`.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $closure = static fn (string $k): ?\Closure => isset($config[$k]) ? \Closure::fromCallable($config[$k]) : null;
        $tokens = $config['tokens'] ?? null;
        return new self(
            username: (string) ($config['username'] ?? ''),
            password: (string) ($config['password'] ?? ''),
            apiKey: (string) ($config['apiKey'] ?? ''),
            sandbox: (bool) ($config['sandbox'] ?? false),
            baseUrl: isset($config['baseUrl']) && $config['baseUrl'] !== '' ? (string) $config['baseUrl'] : null,
            timeoutMs: (int) ($config['timeoutMs'] ?? 8000),
            now: $closure('now'),
            tokens: $tokens instanceof CanadiaTokenStore ? $tokens : null,
            decimals: $closure('decimals'),
            log: $closure('log'),
        );
    }

    /** Never print the password or the key. */
    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'sandbox' => $this->sandbox, 'baseUrl' => $this->baseUrl];
    }
}
