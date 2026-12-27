<?php
declare(strict_types=1);

final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

/** Typed, validated access to a JSON request body. */
final class Input
{
    public function __construct(private array $data)
    {
    }

    private function fail(string $key, string $must): never
    {
        throw new ApiError(422, "'$key' $must");
    }

    public function has(string $key): bool
    {
        return isset($this->data[$key]);
    }

    public function str(string $key, int $max = 200): string
    {
        $v = $this->data[$key] ?? null;
        if (!is_string($v) || trim($v) === '' || strlen($v) > $max) {
            $this->fail($key, "must be a non-empty string of at most $max characters");
        }
        return trim($v);
    }

    public function id(string $key): int
    {
        $v = $this->data[$key] ?? null;
        if (!is_int($v) || $v < 1 || $v > 2147483647) {
            $this->fail($key, 'must be a positive integer');
        }
        return $v;
    }

    /** A mark or percentage: 0 to 9999.99 with at most two decimals. */
    public function number(string $key): float
    {
        $v = $this->data[$key] ?? null;
        if ((!is_int($v) && !is_float($v)) || $v < 0 || $v > 9999.99 || abs($v * 100 - round($v * 100)) > 1e-7) {
            $this->fail($key, 'must be a number from 0 to 9999.99 with at most 2 decimals');
        }
        return (float) $v;
    }

    public function bool(string $key): bool
    {
        $v = $this->data[$key] ?? false;
        if (!is_bool($v)) {
            $this->fail($key, 'must be true or false');
        }
        return $v;
    }

    public function date(string $key): string
    {
        $v = $this->data[$key] ?? null;
        $d = is_string($v) ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        if (!$d || $d->format('Y-m-d') !== $v) {
            $this->fail($key, 'must be a date as YYYY-MM-DD');
        }
        return $v;
    }

    /** @return Input[] */
    public function list(string $key): array
    {
        $v = $this->data[$key] ?? null;
        if (!is_array($v) || !$v || !array_is_list($v) || array_filter($v, fn ($x) => !is_array($x))) {
            $this->fail($key, 'must be a non-empty list of objects');
        }
        return array_map(fn (array $x) => new Input($x), $v);
    }
}