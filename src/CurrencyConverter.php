<?php

declare(strict_types=1);

/**
 * Converts prices to the display currency using daily ECB rates
 * from frankfurter.dev (free, no API key). Rates are cached for 12 hours.
 */
final class CurrencyConverter
{
    private const CACHE_TTL = 43200;

    private ?float $rate = null;

    public function __construct(
        private readonly string $from,
        private readonly string $to,
        private readonly string $cacheDir,
    ) {
    }

    public function isConverting(): bool
    {
        return $this->from !== $this->to;
    }

    public function target(): string
    {
        return $this->to;
    }

    public function convert(?float $amount): ?float
    {
        if ($amount === null || !$this->isConverting()) {
            return $amount;
        }
        return round($amount * $this->rate(), 2);
    }

    private function rate(): float
    {
        if ($this->rate === null) {
            $file = sprintf('%s/rate-%s-%s.json', $this->cacheDir, $this->from, $this->to);
            $data = cache_remember($file, self::CACHE_TTL, function (): array {
                $response = http_get_json(sprintf(
                    'https://api.frankfurter.dev/v1/latest?base=%s&symbols=%s',
                    rawurlencode($this->from),
                    rawurlencode($this->to)
                ), 15);
                $rate = $response['rates'][$this->to] ?? null;
                if (!is_numeric($rate)) {
                    throw new RuntimeException("Unsupported currency conversion {$this->from} → {$this->to}.");
                }
                return ['rate' => (float) $rate, 'date' => $response['date'] ?? null];
            });
            $this->rate = (float) $data['rate'];
        }
        return $this->rate;
    }
}
