<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

/**
 * Outcome of one virus scan.
 */
final readonly class ScanResult
{
    public const string CLEAN = 'clean';

    public const string INFECTED = 'infected';

    /** The scanner could not give a verdict (not configured, unreachable, error). */
    public const string UNAVAILABLE = 'unavailable';

    /** Testing mode only: not infected by the test signature, but NOT verified by a real scanner. */
    public const string UNVERIFIED = 'unverified';

    private function __construct(public string $outcome, public string $engine, public ?string $signature = null) {}

    public static function clean(string $engine): self
    {
        return new self(self::CLEAN, $engine);
    }

    public static function infected(string $engine, string $signature): self
    {
        return new self(self::INFECTED, $engine, $signature);
    }

    public static function unavailable(string $engine): self
    {
        return new self(self::UNAVAILABLE, $engine);
    }

    public static function unverified(string $engine): self
    {
        return new self(self::UNVERIFIED, $engine);
    }
}
