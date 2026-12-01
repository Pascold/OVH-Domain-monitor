<?php

declare(strict_types=1);

/**
 * Looks up registration and expiration dates of domains via RDAP
 * (the JSON successor of WHOIS, free and without API keys).
 *
 * The RDAP server for each TLD comes from the official IANA bootstrap file.
 * Results are cached for 24 hours (failed lookups for 6 hours).
 */
final class RdapLookup
{
    private const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
    private const BOOTSTRAP_TTL = 604800; // 7 days
    private const RESULT_TTL = 86400;
    private const FAILED_TTL = 21600;

    public function __construct(private readonly string $cacheDir)
    {
    }

    /**
     * @param list<string> $domains
     * @return array<string, array{registration: ?string, expiration: ?string, error: ?string}>
     */
    public function lookup(array $domains): array
    {
        $cacheFile = $this->cacheDir . '/rdap.json';
        $cache = is_file($cacheFile) ? (json_decode((string) file_get_contents($cacheFile), true) ?: []) : [];
        $now = time();

        $results = [];
        $toFetch = [];
        foreach ($domains as $domain) {
            $entry = $cache[$domain] ?? null;
            $ttl = ($entry['error'] ?? null) === null ? self::RESULT_TTL : self::FAILED_TTL;
            if ($entry !== null && $now - (int) $entry['fetchedAt'] < $ttl) {
                $results[$domain] = $entry;
            } else {
                $toFetch[] = $domain;
            }
        }

        if ($toFetch !== []) {
            foreach ($this->fetch($toFetch) as $domain => $entry) {
                $results[$domain] = $cache[$domain] = $entry + ['fetchedAt' => $now];
            }
            @mkdir($this->cacheDir, 0775, true);
            @file_put_contents($cacheFile, json_encode($cache, JSON_PRETTY_PRINT), LOCK_EX);
        }

        return array_map(
            static fn (array $entry): array => array_diff_key($entry, ['fetchedAt' => true]),
            $results
        );
    }

    /** @param list<string> $domains */
    private function fetch(array $domains): array
    {
        $servers = $this->servers();
        $results = [];
        $multi = curl_multi_init();
        $handles = [];

        foreach ($domains as $domain) {
            $base = $this->serverFor($domain, $servers);
            if ($base === null) {
                $results[$domain] = $this->entry(error: 'No RDAP service for this extension');
                continue;
            }
            $handle = curl_init($base . 'domain/' . rawurlencode($domain));
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['Accept: application/rdap+json, application/json'],
                CURLOPT_USERAGENT => 'OVH-Domain-Monitor/1.0',
            ]);
            $handles[$domain] = $handle;
            curl_multi_add_handle($multi, $handle);
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        foreach ($handles as $domain => $handle) {
            $body = (string) curl_multi_getcontent($handle);
            $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $curlError = curl_error($handle);
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);

            $data = json_decode($body, true);
            if ($curlError !== '' || $code >= 400 || !is_array($data)) {
                $results[$domain] = $this->entry(error: $curlError !== '' ? $curlError : "RDAP returned HTTP $code");
                continue;
            }

            $dates = [];
            foreach ($data['events'] ?? [] as $event) {
                $dates[$event['eventAction'] ?? ''] = isset($event['eventDate'])
                    ? date('Y-m-d', (int) strtotime($event['eventDate']))
                    : null;
            }
            $results[$domain] = $this->entry($dates['registration'] ?? null, $dates['expiration'] ?? null);
        }
        curl_multi_close($multi);

        return $results;
    }

    private function entry(?string $registration = null, ?string $expiration = null, ?string $error = null): array
    {
        return compact('registration', 'expiration', 'error');
    }

    /** Longest matching TLD from the bootstrap (e.g. "com.pl" before "pl"). */
    private function serverFor(string $domain, array $servers): ?string
    {
        $labels = explode('.', $domain);
        for ($i = 1, $n = count($labels); $i < $n; $i++) {
            $suffix = implode('.', array_slice($labels, $i));
            if (isset($servers[$suffix])) {
                return $servers[$suffix];
            }
        }
        return null;
    }

    /** @return array<string, string> TLD => RDAP base URL (with trailing slash) */
    private function servers(): array
    {
        return cache_remember($this->cacheDir . '/rdap-bootstrap.json', self::BOOTSTRAP_TTL, static function (): array {
            $bootstrap = http_get_json(self::BOOTSTRAP_URL, 20);
            $servers = [];
            foreach ($bootstrap['services'] ?? [] as [$tlds, $urls]) {
                // Prefer HTTPS endpoints
                usort($urls, static fn (string $a, string $b): int => str_starts_with($b, 'https') <=> str_starts_with($a, 'https'));
                foreach ($tlds as $tld) {
                    $servers[strtolower($tld)] = rtrim($urls[0], '/') . '/';
                }
            }
            return $servers;
        });
    }
}
