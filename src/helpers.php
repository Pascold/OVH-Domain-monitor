<?php

declare(strict_types=1);

/** Escape a value for safe HTML output. */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Return cached JSON data from $file if younger than $ttl seconds,
 * otherwise compute it with $producer and store it.
 */
function cache_remember(string $file, int $ttl, callable $producer): mixed
{
    if ($ttl > 0 && is_file($file) && time() - (int) filemtime($file) < $ttl) {
        $data = json_decode((string) file_get_contents($file), true);
        if ($data !== null) {
            return $data;
        }
    }

    $data = $producer();

    if ($ttl > 0) {
        @mkdir(dirname($file), 0775, true);
        @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    return $data;
}

/** Simple GET request returning decoded JSON. */
function http_get_json(string $url, int $timeout = 30): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'OVH-Domain-Monitor/1.0',
    ]);
    $body = curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($body === false) {
        throw new RuntimeException("Request to $url failed: $error");
    }
    if ($code >= 400) {
        throw new RuntimeException("Request to $url returned HTTP $code.");
    }

    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException("Invalid JSON received from $url.");
    }

    return $data;
}

/** Whole days from today until the given date (negative = in the past). */
function days_until(string $date): int
{
    return (int) floor((strtotime($date) - strtotime('today')) / 86400);
}

/** "in 12 days", "today", "3 days ago". */
function relative_days(int $days): string
{
    return match (true) {
        $days < 0 => abs($days) . ' days ago',
        $days === 0 => 'today',
        $days === 1 => 'tomorrow',
        default => "in $days days",
    };
}

/** Format an amount like "16.69 PLN", "$12.34", "€9.99". */
function format_money(?float $amount, string $currency): string
{
    if ($amount === null) {
        return '—';
    }

    // Non-breaking spaces keep "1 158.29 PLN" on one line
    $number = number_format($amount, 2, '.', "\u{00A0}");
    return match ($currency) {
        'USD', 'CAD', 'AUD' => '$' . $number,
        'EUR' => '€' . $number,
        'GBP' => '£' . $number,
        default => $number . "\u{00A0}" . $currency,
    };
}
