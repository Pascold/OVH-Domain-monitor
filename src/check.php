<?php

declare(strict_types=1);

/**
 * Runs the domain check and prepares all data for the dashboard and cron.php.
 *
 * Set $forceRefresh = true before including this file to bypass the results cache.
 * Defines: $error, $pricingError, $warnings, $results, $checkedAt, $fromCache, $invalid,
 *          $title, $currency, $converter, $includeTax.
 */

$forceRefresh ??= false;

require __DIR__ . '/helpers.php';
require __DIR__ . '/Env.php';
require __DIR__ . '/OvhDomainChecker.php';
require __DIR__ . '/OvhPricing.php';
require __DIR__ . '/CurrencyConverter.php';

const CACHE_DIR = __DIR__ . '/../cache'; // project root /cache

/** Turns "https://www.Example.com/path" into "www.example.com" (and IDN into punycode). */
function normalizeDomain(string $domain): ?string
{
    $domain = strtolower(trim($domain));
    $domain = preg_replace('#^[a-z]+://#', '', $domain) ?? $domain;
    $domain = rtrim(explode('/', $domain, 2)[0], '.');

    // Internationalized domain names require the intl extension
    if (preg_match('/[^\x20-\x7e]/', $domain)) {
        if (!function_exists('idn_to_ascii')) {
            return null;
        }
        $domain = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain;
    }

    $valid = preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain);
    return $valid ? $domain : null;
}

$error = null;
$pricingError = null;
$warnings = [];
$results = [];
$checkedAt = null;
$fromCache = false;
$invalid = [];
$title = 'OVH Domain Monitor';
$currency = '';
$converter = null;
$includeTax = true;

try {
    $env = Env::load(__DIR__ . '/../config.env');
    $title = $env->get('APP_TITLE', $title);
    date_default_timezone_set($env->get('TIMEZONE', 'UTC'));

    $domains = [];
    foreach ($env->list('DOMAINS') as $raw) {
        $normalized = normalizeDomain($raw);
        $normalized !== null ? $domains[$normalized] = true : $invalid[] = $raw;
    }
    $domains = array_keys($domains);

    if ($domains === []) {
        throw new RuntimeException('No domains to check. Fill in DOMAINS in config.env.');
    }

    $baseUrl = OvhDomainChecker::baseUrlFor($env->get('OVH_ENDPOINT', 'ovh-eu'));
    $subsidiary = strtoupper($env->get('OVH_SUBSIDIARY', 'PL'));
    $includeTax = $env->bool('PRICES_INCLUDE_TAX', true);

    // --- Availability (cached) ---
    $ttl = max(0, $env->int('CACHE_TTL', 600));
    $cacheFile = CACHE_DIR . '/results.json';
    $cacheKey = sha1('v3|' . implode(',', $domains) . '|' . $subsidiary);

    $cache = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
    if (
        !$forceRefresh && $ttl > 0 && is_array($cache)
        && ($cache['key'] ?? null) === $cacheKey
        && time() - (int) ($cache['checkedAt'] ?? 0) < $ttl
    ) {
        $results = $cache['results'];
        $warnings = $cache['warnings'] ?? [];
        $checkedAt = (int) $cache['checkedAt'];
        $fromCache = true;
    } else {
        $checker = new OvhDomainChecker(
            baseUrl: $baseUrl,
            subsidiary: $subsidiary,
            appKey: $env->get('OVH_APP_KEY'),
            appSecret: $env->get('OVH_APP_SECRET'),
            consumerKey: $env->get('OVH_CONSUMER_KEY'),
        );
        $results = $checker->checkMany($domains);
        $warnings = $checker->warnings();
        $checkedAt = time();

        if ($ttl > 0) {
            @mkdir(CACHE_DIR, 0775, true);
            @file_put_contents($cacheFile, json_encode(
                ['key' => $cacheKey, 'checkedAt' => $checkedAt, 'results' => $results, 'warnings' => $warnings],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            ), LOCK_EX);
        }
    }

    // --- Prices (public catalog + optional currency conversion) ---
    try {
        $pricing = new OvhPricing($baseUrl, $subsidiary, $includeTax, CACHE_DIR);
        $currency = strtoupper($env->get('CURRENCY', $pricing->currency()));
        $converter = new CurrencyConverter($pricing->currency(), $currency, CACHE_DIR);

        foreach ($results as $domain => $item) {
            $prices = null;
            if ($item['status'] === OvhDomainChecker::STATUS_AVAILABLE) {
                if ($item['premium']) {
                    $prices = [
                        'firstYear' => $converter->convert($item['premiumPrice']['value'] ?? null),
                        'twoYears' => null,
                        'renewal' => null,
                        'promo' => null,
                    ];
                } elseif ($catalogPrices = $pricing->forDomain($domain)) {
                    $prices = [
                        'firstYear' => $converter->convert($catalogPrices['firstYear']),
                        'twoYears' => $converter->convert($catalogPrices['twoYears']),
                        'renewal' => $converter->convert($catalogPrices['renewal']),
                        'promo' => $catalogPrices['promo'],
                    ];
                }
            } elseif ($item['status'] === OvhDomainChecker::STATUS_OWNED && ($catalogPrices = $pricing->forDomain($domain))) {
                // Owned domains: only the renewal price is relevant
                $prices = [
                    'firstYear' => null,
                    'twoYears' => null,
                    'renewal' => $converter->convert($catalogPrices['renewal']),
                    'promo' => null,
                ];
            }
            $results[$domain]['prices'] = $prices;
        }
    } catch (Throwable $exception) {
        $pricingError = $exception->getMessage();
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
