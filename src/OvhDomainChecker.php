<?php

declare(strict_types=1);

/**
 * Checks domain availability through the OVHcloud API (order cart /order/cart).
 *
 * Querying domain offers in a cart requires authentication, so every request
 * is signed with API keys (Application Key / Secret / Consumer Key).
 */
final class OvhDomainChecker
{
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_TAKEN = 'taken';
    public const STATUS_OWNED = 'owned';
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_ERROR = 'error';

    private const ENDPOINTS = [
        'ovh-eu' => 'https://eu.api.ovh.com/1.0',
        'ovh-ca' => 'https://ca.api.ovh.com/1.0',
        'ovh-us' => 'https://api.us.ovhcloud.com/1.0',
    ];

    private ?int $timeDelta = null;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $subsidiary = 'PL',
        private readonly string $appKey = '',
        private readonly string $appSecret = '',
        private readonly string $consumerKey = '',
        private readonly int $timeout = 15,
    ) {
    }

    /** Resolve "ovh-eu" / "ovh-ca" / "ovh-us" (or a custom URL) to an API base URL. */
    public static function baseUrlFor(string $endpoint): string
    {
        return self::ENDPOINTS[$endpoint] ?? rtrim($endpoint, '/');
    }

    /**
     * @param list<string> $domains
     * @return array<string, array{domain: string, status: string, premium: bool, premiumPrice: ?array, message: ?string, expiration: ?string, autoRenew: ?bool}>
     */
    public function checkMany(array $domains): array
    {
        $results = [];
        if ($domains === []) {
            return $results;
        }

        if ($this->appKey === '' || $this->appSecret === '' || $this->consumerKey === '') {
            throw new RuntimeException(
                'Missing OVH API keys. Set OVH_APP_KEY, OVH_APP_SECRET and OVH_CONSUMER_KEY in config.env (see README).'
            );
        }

        $cart = $this->request('POST', '/order/cart', [
            'ovhSubsidiary' => $this->subsidiary,
            'description' => 'OVH Domain Monitor',
        ]);
        $cartId = $cart['cartId'] ?? null;
        if (!is_string($cartId)) {
            throw new RuntimeException('OVH did not return a cart ID.');
        }

        // Query all domains in parallel
        $paths = [];
        foreach ($domains as $domain) {
            $paths[$domain] = sprintf('/order/cart/%s/domain?domain=%s', rawurlencode($cartId), rawurlencode($domain));
        }

        foreach ($this->parallelGet($paths) as $domain => $response) {
            $results[$domain] = $response['error'] !== null
                ? $this->result($domain, self::STATUS_ERROR, message: $response['error'])
                : $this->interpret($domain, $response['data']);
        }

        $this->markOwned($results);

        return $results;
    }

    /** Non-fatal problems from the last check (e.g. missing API rights for owned domains). */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Domains already in the user's OVH account get the "owned" status
     * together with their expiration date and auto-renew setting.
     */
    private function markOwned(array &$results): void
    {
        try {
            $owned = $this->request('GET', '/domain');
        } catch (RuntimeException $exception) {
            $this->warnings[] = 'Could not read your OVH domains (' . $exception->getMessage() . '). '
                . 'Add the GET /domain and GET /domain/* rights to your API key to see owned domains and their expiry dates.';
            return;
        }

        $owned = array_map('strtolower', array_filter($owned, 'is_string'));
        $mine = array_values(array_intersect(array_keys($results), $owned));
        if ($mine === []) {
            return;
        }

        $paths = [];
        foreach ($mine as $domain) {
            $paths[$domain] = '/domain/' . rawurlencode($domain) . '/serviceInfos';
        }

        foreach ($this->parallelGet($paths) as $domain => $response) {
            $info = $response['data'] ?? [];
            $renew = $info['renew'] ?? [];
            $results[$domain] = array_merge($this->result(
                $domain,
                self::STATUS_OWNED,
                message: $response['error'] !== null ? 'Could not load service info: ' . $response['error'] : null,
            ), [
                'expiration' => $info['expiration'] ?? null,
                'autoRenew' => ($renew['automatic'] ?? false) === true && ($renew['deleteAtExpiration'] ?? false) !== true,
            ]);
        }
    }

    /**
     * Run signed GET requests in parallel.
     *
     * @param array<string, string> $paths key => API path
     * @return array<string, array{data: ?array, error: ?string}>
     */
    private function parallelGet(array $paths): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($paths as $key => $path) {
            $handles[$key] = $this->makeHandle('GET', $path);
            curl_multi_add_handle($multi, $handles[$key]);
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $responses = [];
        foreach ($handles as $key => $handle) {
            $body = (string) curl_multi_getcontent($handle);
            $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $curlError = curl_error($handle);
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);

            $data = json_decode($body, true);
            $error = null;
            if ($curlError !== '') {
                $error = $curlError;
            } elseif ($code >= 400 || !is_array($data)) {
                $error = (is_array($data) ? ($data['message'] ?? null) : null) ?? "HTTP $code";
            }

            $responses[$key] = ['data' => $error === null ? $data : null, 'error' => $error];
        }
        curl_multi_close($multi);

        return $responses;
    }

    /**
     * OVH returns a list of offers. A "create" offer that is orderable means the domain
     * can be registered; a "transfer" offer means it is already taken.
     *
     * @param array<int, mixed> $offers
     */
    private function interpret(string $domain, array $offers): array
    {
        $create = null;
        $hasTransfer = false;

        foreach ($offers as $offer) {
            if (!is_array($offer)) {
                continue;
            }
            $action = $offer['action'] ?? null;
            if ($action === 'create' && ($offer['orderable'] ?? false) === true) {
                $create ??= $offer;
            } elseif ($action === 'transfer') {
                $hasTransfer = true;
            }
        }

        if ($create !== null) {
            $premium = str_contains((string) ($create['pricingMode'] ?? ''), 'premium');
            return $this->result(
                $domain,
                self::STATUS_AVAILABLE,
                $premium,
                $premium ? $this->extractPrice($create) : null
            );
        }

        if ($hasTransfer) {
            return $this->result($domain, self::STATUS_TAKEN);
        }

        return $this->result($domain, self::STATUS_UNKNOWN, message: 'No offers – this extension may not be supported by OVH.');
    }

    /** Cart price of an offer (used for premium domains, which are not priced in the catalog). */
    private function extractPrice(array $offer): ?array
    {
        $prices = $offer['prices'] ?? [];
        foreach (['TOTAL', 'PRICE'] as $label) {
            foreach ($prices as $price) {
                if (($price['label'] ?? null) === $label && isset($price['price']['value'])) {
                    return [
                        'value' => (float) $price['price']['value'],
                        'currency' => (string) ($price['price']['currencyCode'] ?? ''),
                    ];
                }
            }
        }
        return null;
    }

    private function result(
        string $domain,
        string $status,
        bool $premium = false,
        ?array $premiumPrice = null,
        ?string $message = null,
    ): array {
        return compact('domain', 'status', 'premium', 'premiumPrice', 'message') + [
            'expiration' => null, // owned domains only
            'autoRenew' => null,
        ];
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        $handle = $this->makeHandle($method, $path, $body);
        $response = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($response === false) {
            throw new RuntimeException('Could not connect to the OVH API: ' . $error);
        }

        $data = json_decode((string) $response, true);
        if ($code >= 400) {
            $message = is_array($data) ? ($data['message'] ?? '') : '';
            throw new RuntimeException(trim("OVH API returned HTTP $code. $message"));
        }

        return is_array($data) ? $data : [];
    }

    private function makeHandle(string $method, string $path, ?array $body = null): CurlHandle
    {
        $url = $this->baseUrl . $path;
        $payload = $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : '';

        // Signature: "$1$" + SHA1(secret+consumerKey+method+url+body+timestamp)
        $timestamp = (string) (time() + $this->getTimeDelta());
        $signature = '$1$' . sha1(implode('+', [
            $this->appSecret, $this->consumerKey, $method, $url, $payload, $timestamp,
        ]));

        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-Ovh-Application: ' . $this->appKey,
                'X-Ovh-Consumer: ' . $this->consumerKey,
                'X-Ovh-Timestamp: ' . $timestamp,
                'X-Ovh-Signature: ' . $signature,
            ],
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'OVH-Domain-Monitor/1.0',
        ]);
        if ($payload !== '') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        return $handle;
    }

    /** Difference between the local clock and the OVH clock (required for signing). */
    private function getTimeDelta(): int
    {
        if ($this->timeDelta === null) {
            $handle = curl_init($this->baseUrl . '/auth/time');
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
            $serverTime = (int) curl_exec($handle);
            curl_close($handle);
            $this->timeDelta = $serverTime > 0 ? $serverTime - time() : 0;
        }
        return $this->timeDelta;
    }
}
