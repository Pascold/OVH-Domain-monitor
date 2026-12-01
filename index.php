<?php

declare(strict_types=1);

require __DIR__ . '/src/helpers.php';
require __DIR__ . '/src/Env.php';
require __DIR__ . '/src/OvhDomainChecker.php';
require __DIR__ . '/src/OvhPricing.php';
require __DIR__ . '/src/CurrencyConverter.php';

const CACHE_DIR = __DIR__ . '/cache';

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
    $env = Env::load(__DIR__ . '/config.env');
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
    $forceRefresh = isset($_GET['refresh']);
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

// JSON mode: index.php?format=json
if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($error ? 500 : 200);
    echo json_encode([
        'ok' => $error === null,
        'error' => $error,
        'pricingError' => $pricingError,
        'warnings' => $warnings,
        'checkedAt' => $checkedAt ? date(DATE_ATOM, $checkedAt) : null,
        'cached' => $fromCache,
        'currency' => $currency ?: null,
        'pricesIncludeTax' => $includeTax,
        'convertedPrices' => $converter?->isConverting() ?? false,
        'results' => array_values(array_map(
            static fn (array $item): array => array_diff_key($item, ['premiumPrice' => true]),
            $results
        )),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$counts = array_count_values(array_column($results, 'status'));
$labels = [
    OvhDomainChecker::STATUS_AVAILABLE => 'Available',
    OvhDomainChecker::STATUS_OWNED => 'Owned',
    OvhDomainChecker::STATUS_TAKEN => 'Taken',
    OvhDomainChecker::STATUS_UNKNOWN => 'Unknown',
    OvhDomainChecker::STATUS_ERROR => 'Error',
];
$approx = $converter?->isConverting() ? '≈ ' : '';
$money = static fn (?float $amount): string => $amount === null ? '—' : $approx . format_money($amount, $currency);

/** "Expires 2027-03-15 (in 104 days) · auto-renew on" + whether it expires within 30 days. */
$expiryInfo = static function (array $item): array {
    if (empty($item['expiration'])) {
        return ['Expiry date unknown', false];
    }
    $days = (int) floor((strtotime($item['expiration']) - strtotime('today')) / 86400);
    $when = match (true) {
        $days < 0 => 'expired ' . abs($days) . ' days ago',
        $days === 0 => 'today',
        default => "in $days days",
    };
    $renew = $item['autoRenew'] ? 'auto-renew on' : 'auto-renew off';
    return [sprintf('Expires %s (%s) · %s', $item['expiration'], $when, $renew), $days <= 30];
};

// Available domains first, then owned ones
uasort($results, static function (array $a, array $b): int {
    $order = ['available' => 0, 'owned' => 1, 'taken' => 2, 'unknown' => 3, 'error' => 4];
    return [$order[$a['status']] ?? 9, $a['domain']] <=> [$order[$b['status']] ?? 9, $b['domain']];
});
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?></title>
    <style>
        :root {
            --bg: #0f1117; --card: #171a23; --border: #262a36; --text: #e6e8ee; --muted: #8b90a0;
            --green: #22c55e; --red: #ef4444; --amber: #f59e0b; --blue: #3b82f6;
        }
        @media (prefers-color-scheme: light) {
            :root { --bg: #f4f5f8; --card: #ffffff; --border: #e3e5eb; --text: #151821; --muted: #646a7a; }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: var(--bg); color: var(--text); line-height: 1.5;
        }
        main { max-width: 960px; margin: 0 auto; padding: 48px 20px; }
        header { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; }
        h1 { margin: 0; font-size: 1.6rem; }
        .meta { color: var(--muted); font-size: .9rem; margin-top: 4px; }
        .btn {
            background: var(--blue); color: #fff; text-decoration: none; padding: 9px 16px;
            border-radius: 8px; font-weight: 600; font-size: .9rem;
        }
        .btn:hover { filter: brightness(1.1); }
        .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin: 28px 0; }
        .stat { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 16px; }
        .stat b { display: block; font-size: 1.8rem; }
        .stat span { color: var(--muted); font-size: .85rem; }
        .list { background: var(--card); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
        .row {
            display: grid; grid-template-columns: minmax(0, 1fr) auto 110px; align-items: center; gap: 16px;
            padding: 14px 18px; border-bottom: 1px solid var(--border);
        }
        .row:last-child { border-bottom: 0; }
        .domain { font-weight: 600; word-break: break-all; }
        .note { color: var(--muted); font-size: .82rem; }
        .prices { display: grid; grid-template-columns: repeat(3, 108px); gap: 8px; text-align: right; }
        .prices div { font-variant-numeric: tabular-nums; font-weight: 600; font-size: .92rem; }
        .prices small { display: block; color: var(--muted); font-weight: 400; font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; }
        .status { text-align: right; }
        .badge {
            display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px;
            font-size: .8rem; font-weight: 600; white-space: nowrap;
        }
        .badge::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
        .available { color: var(--green); background: color-mix(in srgb, var(--green) 14%, transparent); }
        .taken     { color: var(--red);   background: color-mix(in srgb, var(--red) 14%, transparent); }
        .owned     { color: var(--blue);  background: color-mix(in srgb, var(--blue) 16%, transparent); }
        .note.soon { color: var(--amber); font-weight: 600; }
        .unknown, .error { color: var(--amber); background: color-mix(in srgb, var(--amber) 14%, transparent); }
        .alert {
            margin-top: 28px; padding: 14px 18px; border-radius: 12px;
            border: 1px solid color-mix(in srgb, var(--red) 40%, transparent);
            background: color-mix(in srgb, var(--red) 10%, transparent);
        }
        .alert.warn { border-color: color-mix(in srgb, var(--amber) 40%, transparent); background: color-mix(in srgb, var(--amber) 10%, transparent); }
        footer { margin-top: 24px; color: var(--muted); font-size: .8rem; text-align: center; }
        footer a { color: inherit; }
        @media (max-width: 720px) {
            .stats { grid-template-columns: 1fr 1fr; }
            .row { grid-template-columns: 1fr auto; }
            .prices { grid-column: 1 / -1; grid-row: 2; grid-template-columns: repeat(3, 1fr); text-align: left; }
        }
    </style>
</head>
<body>
<main>
    <header>
        <div>
            <h1><?= e($title) ?></h1>
            <?php if ($checkedAt): ?>
                <div class="meta">
                    Last checked: <?= e(date('Y-m-d H:i:s', $checkedAt)) ?>
                    <?= $fromCache ? '(cached)' : '' ?>
                    <?php if ($currency): ?>
                        · Prices in <?= e($currency) ?>, <?= $includeTax ? 'incl.' : 'excl.' ?> VAT
                        <?= $approx ? '(converted at the ECB rate)' : '' ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <a class="btn" href="?refresh=1">↻ Check now</a>
    </header>

    <?php if ($error): ?>
        <div class="alert"><strong>Error:</strong> <?= e($error) ?></div>
    <?php else: ?>
        <section class="stats">
            <div class="stat"><b style="color: var(--green)"><?= $counts['available'] ?? 0 ?></b><span>Available</span></div>
            <div class="stat"><b style="color: var(--blue)"><?= $counts['owned'] ?? 0 ?></b><span>Owned</span></div>
            <div class="stat"><b style="color: var(--red)"><?= $counts['taken'] ?? 0 ?></b><span>Taken</span></div>
            <div class="stat"><b><?= count($results) ?></b><span>Monitored</span></div>
        </section>

        <section class="list">
            <?php foreach ($results as $item): ?>
                <?php $prices = $item['prices'] ?? null; ?>
                <div class="row">
                    <div>
                        <div class="domain"><?= e($item['domain']) ?></div>
                        <?php if ($item['status'] === OvhDomainChecker::STATUS_OWNED): ?>
                            <?php [$expiryText, $expiresSoon] = $expiryInfo($item); ?>
                            <div class="note<?= $expiresSoon ? ' soon' : '' ?>"><?= e($expiryText) ?></div>
                        <?php endif; ?>
                        <?php if ($item['message']): ?>
                            <div class="note"><?= e($item['message']) ?></div>
                        <?php elseif ($item['premium']): ?>
                            <div class="note">Premium domain – renewal price set by the registry</div>
                        <?php elseif (!empty($prices['promo'])): ?>
                            <div class="note">🏷 <?= e($prices['promo']) ?> (2-year price)</div>
                        <?php endif; ?>
                    </div>
                    <div class="prices">
                        <?php if ($prices): ?>
                            <div><small>1st year</small><?= e($money($prices['firstYear'])) ?></div>
                            <div><small>2 years</small><?= e($money($prices['twoYears'])) ?></div>
                            <div><small>Renewal / yr</small><?= e($money($prices['renewal'])) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="status">
                        <span class="badge <?= e($item['status']) ?>"><?= e($labels[$item['status']] ?? $item['status']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php foreach ($warnings as $warning): ?>
        <div class="alert warn"><strong>Warning:</strong> <?= e($warning) ?></div>
    <?php endforeach; ?>

    <?php if ($pricingError): ?>
        <div class="alert warn"><strong>Prices unavailable:</strong> <?= e($pricingError) ?></div>
    <?php endif; ?>

    <?php if ($invalid): ?>
        <div class="alert warn">
            <strong>Skipped invalid entries</strong> (domains with non-ASCII characters require the PHP intl extension):
            <?= e(implode(', ', $invalid)) ?>
        </div>
    <?php endif; ?>

    <footer>Data from the OVHcloud API · <a href="?format=json">JSON</a></footer>
</main>
</body>
</html>
