<?php

declare(strict_types=1);

$forceRefresh = isset($_GET['refresh']);
require __DIR__ . '/src/check.php';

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

// Total 1st-year cost of all available domains, their yearly renewal afterwards,
// and the yearly renewal of the domains you already own
$totalFirstYear = $totalRenewal = $ownedRenewal = 0.0;
$unpriced = 0;
foreach ($results as $item) {
    if ($item['status'] === OvhDomainChecker::STATUS_OWNED) {
        $ownedRenewal += $item['prices']['renewal'] ?? 0;
        continue;
    }
    if ($item['status'] !== OvhDomainChecker::STATUS_AVAILABLE) {
        continue;
    }
    if (($item['prices']['firstYear'] ?? null) === null) {
        $unpriced++;
        continue;
    }
    $totalFirstYear += $item['prices']['firstYear'];
    $totalRenewal += $item['prices']['renewal'] ?? 0;
}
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
    $days = days_until($item['expiration']);
    $renew = $item['autoRenew'] ? 'auto-renew on' : 'auto-renew off';
    return [sprintf('Expires %s (%s) · %s', $item['expiration'], relative_days($days), $renew), $days <= 30];
};

/**
 * Taken domains (RDAP): "Registered until 2027-06-18 (in 199 days) · since 2016",
 * or, when the registry hides the expiry date, the registration date and its yearly anniversary.
 */
$registryInfo = static function (array $item): array {
    $registry = $item['registry'] ?? null;
    if (!$registry || ($registry['expiration'] === null && $registry['registration'] === null)) {
        return [$registry['error'] ?? null ? 'No registry data (' . $registry['error'] . ')' : null, false];
    }

    $since = $registry['registration'] ? ' · since ' . substr($registry['registration'], 0, 4) : '';
    if ($registry['expiration'] !== null) {
        $days = days_until($registry['expiration']);
        return [sprintf('Registered until %s (%s)%s', $registry['expiration'], relative_days($days), $since), $days <= 30];
    }

    // Domains renew in whole years, so the next anniversary is the earliest possible expiry
    $anniversary = date('Y') . substr($registry['registration'], 4);
    if (days_until($anniversary) < 0) {
        $anniversary = (date('Y') + 1) . substr($registry['registration'], 4);
    }
    $days = days_until($anniversary);
    return [sprintf(
        'Registered %s · expiry hidden, next anniversary %s (%s)',
        $registry['registration'],
        $anniversary,
        relative_days($days)
    ), $days <= 30];
};

// Available first, then owned, then taken (soonest expiry first)
uasort($results, static function (array $a, array $b): int {
    $order = ['available' => 0, 'owned' => 1, 'taken' => 2, 'unknown' => 3, 'error' => 4];
    $key = static fn (array $r): array => [
        $order[$r['status']] ?? 9,
        $r['status'] === 'taken' ? ($r['registry']['expiration'] ?? '9999') : '',
        $r['domain'],
    ];
    return $key($a) <=> $key($b);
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
        .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin: 28px 0 12px; }
        .costs {
            display: grid; grid-template-columns: repeat(3, 1fr); margin-bottom: 28px;
            background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        }
        .cost { padding: 16px 18px; display: flex; flex-direction: column; gap: 2px; }
        .cost + .cost { border-left: 1px solid var(--border); }
        .cost span { color: var(--muted); font-size: .8rem; text-transform: uppercase; letter-spacing: .03em; }
        .cost b { font-size: 1.45rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .cost em { font-style: normal; font-size: .9rem; font-weight: 500; color: var(--muted); }
        .cost small { color: var(--muted); font-size: .8rem; }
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
            .costs { grid-template-columns: 1fr; }
            .cost + .cost { border-left: 0; border-top: 1px solid var(--border); }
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

        <?php if ($currency && ($totalFirstYear > 0 || $ownedRenewal > 0)): ?>
            <section class="costs">
                <div class="cost">
                    <span>Buy all available – 1st year</span>
                    <b style="color: var(--green)"><?= e($money($totalFirstYear)) ?></b>
                    <small><?= $counts['available'] ?? 0 ?> domains<?= $unpriced ? " · $unpriced without price" : '' ?></small>
                </div>
                <div class="cost">
                    <span>Their renewal after that</span>
                    <b><?= e($money($totalRenewal)) ?><em> / yr</em></b>
                    <small>from the 2nd year on</small>
                </div>
                <div class="cost">
                    <span>Total renewal incl. owned</span>
                    <b style="color: var(--blue)"><?= e($money($totalRenewal + $ownedRenewal)) ?><em> / yr</em></b>
                    <small>+ <?= e($money($ownedRenewal)) ?> for your <?= $counts['owned'] ?? 0 ?> owned</small>
                </div>
            </section>
        <?php endif; ?>

        <section class="list">
            <?php foreach ($results as $item): ?>
                <?php $prices = $item['prices'] ?? null; ?>
                <div class="row">
                    <div>
                        <div class="domain"><?= e($item['domain']) ?></div>
                        <?php if ($item['status'] === OvhDomainChecker::STATUS_OWNED): ?>
                            <?php [$expiryText, $expiresSoon] = $expiryInfo($item); ?>
                            <div class="note<?= $expiresSoon ? ' soon' : '' ?>"><?= e($expiryText) ?></div>
                        <?php elseif ($item['status'] === OvhDomainChecker::STATUS_TAKEN): ?>
                            <?php [$registryText, $expiresSoon] = $registryInfo($item); ?>
                            <?php if ($registryText): ?>
                                <div class="note<?= $expiresSoon ? ' soon' : '' ?>"><?= e($registryText) ?></div>
                            <?php endif; ?>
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
