<?php

declare(strict_types=1);

namespace OffloadProject\Toggle\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A time window during which a toggle is allowed to be active.
 *
 * Either bound may be open (null). The start is inclusive and the end is exclusive.
 */
final class Window
{
    public readonly ?CarbonImmutable $startsAt;

    public readonly ?CarbonImmutable $endsAt;

    public function __construct(
        DateTimeInterface|string|null $startsAt = null,
        DateTimeInterface|string|null $endsAt = null,
    ) {
        $this->startsAt = self::normalize($startsAt);
        $this->endsAt = self::normalize($endsAt);

        if ($this->startsAt !== null && $this->endsAt !== null && $this->endsAt->lessThanOrEqualTo($this->startsAt)) {
            throw new InvalidArgumentException(
                "Toggle window end ({$this->endsAt->toIso8601String()}) must be after its start ({$this->startsAt->toIso8601String()})."
            );
        }
    }

    /**
     * Build a window from an array with optional "starts_at" / "ends_at" keys.
     *
     * Returns null when neither bound is set.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function fromArray(array $values): ?self
    {
        $startsAt = $values['starts_at'] ?? null;
        $endsAt = $values['ends_at'] ?? null;

        if (($startsAt === null || $startsAt === '') && ($endsAt === null || $endsAt === '')) {
            return null;
        }

        return new self(self::assertTime($startsAt, 'starts_at'), self::assertTime($endsAt, 'ends_at'));
    }

    /**
     * Build a window from a database row. Missing columns (migration not yet run) are treated as unset.
     */
    public static function fromRow(object $row): ?self
    {
        return self::fromArray([
            'starts_at' => $row->starts_at ?? null,
            'ends_at' => $row->ends_at ?? null,
        ]);
    }

    /**
     * Whether the given moment (default: now) falls inside the window.
     */
    public function contains(?DateTimeInterface $moment = null): bool
    {
        $moment = $moment === null ? CarbonImmutable::now() : CarbonImmutable::instance($moment);

        if ($this->startsAt !== null && $moment->lessThan($this->startsAt)) {
            return false;
        }

        return $this->endsAt === null || $moment->lessThan($this->endsAt);
    }

    /**
     * Whether the window starts in the future relative to the given moment.
     */
    public function isPending(?DateTimeInterface $moment = null): bool
    {
        $moment = $moment === null ? CarbonImmutable::now() : CarbonImmutable::instance($moment);

        return $this->startsAt !== null && $moment->lessThan($this->startsAt);
    }

    /**
     * Whether the window has already ended relative to the given moment.
     */
    public function hasEnded(?DateTimeInterface $moment = null): bool
    {
        $moment = $moment === null ? CarbonImmutable::now() : CarbonImmutable::instance($moment);

        return $this->endsAt !== null && $moment->greaterThanOrEqualTo($this->endsAt);
    }

    /**
     * The next moment after the given one at which the window opens or closes, if any.
     */
    public function nextTransitionAfter(?DateTimeInterface $moment = null): ?CarbonImmutable
    {
        $moment = $moment === null ? CarbonImmutable::now() : CarbonImmutable::instance($moment);

        foreach ([$this->startsAt, $this->endsAt] as $boundary) {
            if ($boundary !== null && $boundary->greaterThan($moment)) {
                return $boundary;
            }
        }

        return null;
    }

    /**
     * @return array{starts_at: ?CarbonImmutable, ends_at: ?CarbonImmutable}
     */
    public function toArray(): array
    {
        return [
            'starts_at' => $this->startsAt,
            'ends_at' => $this->endsAt,
        ];
    }

    private static function normalize(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $time = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse($value);

        // Store and compare in the application timezone so database values round-trip correctly.
        return $time->setTimezone(date_default_timezone_get());
    }

    private static function assertTime(mixed $value, string $key): DateTimeInterface|string|null
    {
        if ($value === null || is_string($value) || $value instanceof DateTimeInterface) {
            return $value;
        }

        throw new InvalidArgumentException("Toggle window \"{$key}\" must be a date string or DateTimeInterface.");
    }
}
