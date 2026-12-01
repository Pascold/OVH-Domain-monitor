<?php

declare(strict_types=1);

/**
 * Cron entry point: forces a fresh check (refreshing the dashboard cache)
 * and prints a short plain-text report.
 *
 *   php cron.php              # run the check
 *   php cron.php --test-ntfy  # send a test notification to the configured ntfy topic
 *
 * Exit code: 0 = OK, 1 = the check failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

if (in_array('--test-ntfy', $argv ?? [], true)) {
    require __DIR__ . '/src/helpers.php';
    require __DIR__ . '/src/Env.php';
    require __DIR__ . '/src/NtfyNotifier.php';

    $ntfy = NtfyNotifier::fromEnv(Env::load(__DIR__ . '/config.env'));
    if ($ntfy === null) {
        exit("NTFY_TOPIC is not set in config.env.\n");
    }
    $ntfy->send('OVH Domain Monitor – test', 'Notifications are working.', NtfyNotifier::PRIORITY_URGENT, ['white_check_mark']);
    exit("Test notification sent.\n");
}

$forceRefresh = true;
require __DIR__ . '/src/check.php';

$line = static fn (string $text = '') => print($text . PHP_EOL);

$line(sprintf('%s – %s', $title, date('Y-m-d H:i')));
$line(str_repeat('=', 40));

if ($error !== null) {
    $line('ERROR: ' . $error);
    exit(1);
}

$money = static fn (?float $amount): string => $amount === null ? '—' : format_money($amount, $currency);
$byStatus = static fn (string $status): array => array_filter($results, static fn (array $r): bool => $r['status'] === $status);

// Available domains
$available = $byStatus(OvhDomainChecker::STATUS_AVAILABLE);
$line(sprintf('Available (%d):', count($available)));
foreach ($available as $item) {
    $prices = $item['prices'] ?? null;
    $line(sprintf(
        '  + %s  1st year: %s, renewal: %s%s',
        $item['domain'],
        $money($prices['firstYear'] ?? null),
        $money($prices['renewal'] ?? null),
        $item['premium'] ? ' [premium]' : ''
    ));
}

if ($notified !== []) {
    $line();
    $line('ntfy: sent urgent notification for ' . implode(', ', $notified));
}

// Owned domains expiring within 30 days
$expiring = array_filter($byStatus(OvhDomainChecker::STATUS_OWNED), static function (array $item): bool {
    return !empty($item['expiration']) && strtotime($item['expiration']) <= strtotime('+30 days');
});
if ($expiring !== []) {
    $line();
    $line(sprintf('Owned – expiring within 30 days (%d):', count($expiring)));
    foreach ($expiring as $item) {
        $line(sprintf(
            '  ! %s  expires %s, auto-renew %s',
            $item['domain'],
            $item['expiration'],
            $item['autoRenew'] ? 'on' : 'OFF'
        ));
    }
}

// Taken domains whose registration ends within 30 days (RDAP) – they may become free soon
$takenSoon = array_filter($byStatus(OvhDomainChecker::STATUS_TAKEN), static function (array $item): bool {
    $expiration = $item['registry']['expiration'] ?? null;
    return $expiration !== null && days_until($expiration) <= 30;
});
if ($takenSoon !== []) {
    $line();
    $line(sprintf('Taken – registration ends within 30 days (%d):', count($takenSoon)));
    foreach ($takenSoon as $item) {
        $line(sprintf('  * %s  registered until %s', $item['domain'], $item['registry']['expiration']));
    }
}

// Problems
$problems = array_merge($byStatus(OvhDomainChecker::STATUS_UNKNOWN), $byStatus(OvhDomainChecker::STATUS_ERROR));
foreach ($warnings as $warning) {
    $line();
    $line('WARNING: ' . $warning);
}
if ($pricingError !== null) {
    $line();
    $line('WARNING: prices unavailable – ' . $pricingError);
}
if ($problems !== []) {
    $line();
    $line(sprintf('Unknown / errors (%d):', count($problems)));
}
foreach ($problems as $item) {
    $line(sprintf('  ? %s  %s', $item['domain'], $item['message'] ?? $item['status']));
}

$counts = array_count_values(array_column($results, 'status'));
$line();
$line(sprintf(
    'Summary: %d available, %d owned, %d taken, %d monitored.',
    $counts['available'] ?? 0,
    $counts['owned'] ?? 0,
    $counts['taken'] ?? 0,
    count($results)
));
