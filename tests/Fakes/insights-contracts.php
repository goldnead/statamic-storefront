<?php

// Loaded explicitly before boot, only when the optional Insights package is absent.

namespace Goldnead\StatamicInsights\Contracts {
    use Goldnead\StatamicInsights\Support\MetricQuery;

    if (! interface_exists('Goldnead\StatamicInsights\Contracts\Metric')) {
        interface Metric
        {
            public function handle(): string;

            public function label(): string;

            public function description(): ?string;

            public function group(): string;

            public function unit(): string;

            public function available(): bool;

            public function value(MetricQuery $query): int|float|null;

            /** @return array<string, int|float> */
            public function series(MetricQuery $query): array;

            /** @return array<string, mixed> */
            public function meta(MetricQuery $query): array;
        }
    }

    if (! interface_exists('Goldnead\StatamicInsights\Contracts\HasFilterOptions')) {
        interface HasFilterOptions
        {
            /** @return array<string, array<int, array{value: string, label: string}>> */
            public function filterOptions(): array;
        }
    }
}

namespace Goldnead\StatamicInsights\Support {
    use Illuminate\Support\Carbon;

    if (! class_exists('Goldnead\StatamicInsights\Support\Unit')) {
        final class Unit
        {
            public const COUNT = 'count';

            public const CURRENCY = 'currency';

            public const PERCENT = 'percent';

            public const DURATION = 'duration';

            /** @return array<int, string> */
            public static function all(): array
            {
                return [self::COUNT, self::CURRENCY, self::PERCENT, self::DURATION];
            }
        }
    }

    if (! class_exists('Goldnead\StatamicInsights\Support\Period')) {
        final class Period
        {
            private function __construct(
                public readonly ?Carbon $from,
                public readonly ?Carbon $to,
                public readonly string $preset,
            ) {}

            /** The first moment after the period, for a half-open comparison. */
            public function toExclusive(): ?Carbon
            {
                return $this->to?->copy()->addSecond()->startOfSecond();
            }

            public static function between(Carbon $from, Carbon $to): self
            {
                return new self($from, $to, 'all');
            }
        }
    }

    if (! class_exists('Goldnead\StatamicInsights\Support\MetricQuery')) {
        final class MetricQuery
        {
            public const BUCKET_DAY = 'day';

            public const BUCKET_MONTH = 'month';

            /** @param  array<string, mixed>  $filters */
            public function __construct(
                public readonly Period $period,
                public readonly string $bucket = self::BUCKET_DAY,
                public readonly array $filters = [],
            ) {}

            public function with(string $key, mixed $value): self
            {
                return new self($this->period, $this->bucket, array_merge($this->filters, [$key => $value]));
            }

            public function filter(string $key, mixed $default = null): mixed
            {
                return $this->filters[$key] ?? $default;
            }
        }
    }
}
