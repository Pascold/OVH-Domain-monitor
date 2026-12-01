<?php

declare(strict_types=1);

/**
 * Minimal .env file parser (KEY=VALUE).
 * Supports comments (#), blank lines and quoted values.
 */
final class Env
{
    /** @var array<string, string> */
    private array $values = [];

    public static function load(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(sprintf(
                'Configuration file "%s" not found. Copy config.env.example to config.env and fill it in.',
                basename($path)
            ));
        }

        $env = new self();
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (str_starts_with($key, 'export ')) {
                $key = trim(substr($key, 7));
            }

            $quoted = strlen($value) >= 2
                && ($value[0] === '"' || $value[0] === "'")
                && $value[-1] === $value[0];

            if ($quoted) {
                $value = substr($value, 1, -1);
            } elseif (($hash = strpos($value, ' #')) !== false) {
                // inline comment: KEY=value # comment
                $value = rtrim(substr($value, 0, $hash));
            }

            $env->values[$key] = $value;
        }

        return $env;
    }

    public function get(string $key, string $default = ''): string
    {
        $value = $this->values[$key] ?? '';
        return $value !== '' ? $value : $default;
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default): bool
    {
        $value = strtolower($this->get($key));
        return match ($value) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => $default,
        };
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        $parts = preg_split('/[\s,;]+/', $this->get($key)) ?: [];
        return array_values(array_filter($parts, static fn (string $v): bool => $v !== ''));
    }
}
