<?php

declare(strict_types=1);

/**
 * Domain prices from the public OVHcloud catalog (/order/catalog/public/domain).
 *
 * The catalog is large (~30 MB), so it is reduced to a compact per-TLD price
 * table and cached for 24 hours.
 */
final class OvhPricing
{
    private const CACHE_TTL = 86400;
    private const MICRO = 100_000_000; // OVH prices are expressed in 1e-8 units

    /** @var array<string, array{first: float, renew: float, promo: ?array}>|null */
    private ?array $table = null;
    private string $currency = '';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $subsidiary,
        private readonly bool $includeTax,
        private readonly string $cacheDir,
    ) {
    }

    /** Currency of the catalog for the configured subsidiary (e.g. PLN for PL). */
    public function currency(): string
    {
        $this->load();
        return $this->currency;
    }

    /**
     * Prices for a domain: first year, first two years, and yearly renewal.
     *
     * @return array{firstYear: float, twoYears: float, renewal: float, promo: ?string}|null
     */
    public function forDomain(string $domain): ?array
    {
        $this->load();
        $plan = $this->table[$this->tldOf($domain)] ?? null;
        if ($plan === null) {
            return null;
        }

        // The second year may be discounted by an active "multi-year" promotion
        $secondYear = $plan['renew'];
        $promoName = null;
        $promo = $plan['promo'];
        $now = time();
        if ($promo !== null
            && ($promo['start'] === null || strtotime($promo['start']) <= $now)
            && ($promo['end'] === null || strtotime($promo['end']) > $now)
        ) {
            $secondYear = $promo['amount'];
            $promoName = $promo['description'];
        }

        return [
            'firstYear' => $plan['first'],
            'twoYears' => round($plan['first'] + $secondYear, 2),
            'renewal' => $plan['renew'],
            'promo' => $promoName,
        ];
    }

    /** Longest known suffix, e.g. "shop.com.pl" -> "com.pl", "example.pl" -> "pl". */
    private function tldOf(string $domain): string
    {
        $labels = explode('.', $domain);
        for ($i = 1, $n = count($labels); $i < $n; $i++) {
            $suffix = implode('.', array_slice($labels, $i));
            if (isset($this->table[$suffix])) {
                return $suffix;
            }
        }
        return (string) end($labels);
    }

    private function load(): void
    {
        if ($this->table !== null) {
            return;
        }

        $file = sprintf('%s/pricing-%s-%s.json', $this->cacheDir, $this->subsidiary, $this->includeTax ? 'gross' : 'net');
        $data = cache_remember($file, self::CACHE_TTL, fn (): array => $this->fetch());

        $this->table = $data['plans'];
        $this->currency = $data['currency'];
    }

    private function fetch(): array
    {
        // Decoding the full catalog needs more than the usual 128 MB
        ini_set('memory_limit', '512M');
        set_time_limit(120);

        $catalog = http_get_json(
            $this->baseUrl . '/order/catalog/public/domain?ovhSubsidiary=' . rawurlencode($this->subsidiary),
            120
        );

        $plans = [];
        foreach ($catalog['plans'] ?? [] as $plan) {
            $first = $renew = null;
            foreach ($plan['pricings'] ?? [] as $pricing) {
                if (($pricing['mode'] ?? '') !== 'create-default') {
                    continue;
                }
                if ($pricing['phase'] === 0 && $first === null) {
                    $first = $pricing;
                } elseif ($pricing['phase'] === 1 && $renew === null) {
                    $renew = $pricing;
                }
            }
            if ($first === null || $renew === null) {
                continue;
            }

            $promo = null;
            foreach ($renew['promotions'] ?? [] as $promotion) {
                if (isset($promotion['total']['value'])) {
                    $promo = [
                        'amount' => $this->amount($promotion['total']['value'], $promotion['total']['tax'] ?? 0),
                        'description' => (string) ($promotion['description'] ?? 'Promotion'),
                        'start' => $promotion['startDate'] ?? null,
                        'end' => $promotion['endDate'] ?? null,
                    ];
                    break;
                }
            }

            $plans[(string) $plan['planCode']] = [
                'first' => $this->amount($first['price'], $first['tax'] ?? 0),
                'renew' => $this->amount($renew['price'], $renew['tax'] ?? 0),
                'promo' => $promo,
            ];
        }

        if ($plans === []) {
            throw new RuntimeException('The OVH price catalog is empty.');
        }

        return [
            'currency' => (string) ($catalog['locale']['currencyCode'] ?? 'EUR'),
            'plans' => $plans,
        ];
    }

    private function amount(int|float $price, int|float $tax): float
    {
        $value = $this->includeTax ? $price + $tax : $price;
        return round($value / self::MICRO, 2);
    }
}
