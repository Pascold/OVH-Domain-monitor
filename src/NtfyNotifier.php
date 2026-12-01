<?php

declare(strict_types=1);

/**
 * Sends push notifications through ntfy (https://ntfy.sh or a self-hosted server).
 * Uses JSON publishing, so titles and messages may contain any UTF-8 characters.
 */
final class NtfyNotifier
{
    public const PRIORITY_URGENT = 5;

    public function __construct(
        private readonly string $serverUrl,
        private readonly string $topic,
        private readonly string $token = '',
        private readonly string $clickUrl = '',
    ) {
    }

    public static function fromEnv(Env $env): ?self
    {
        $topic = $env->get('NTFY_TOPIC');
        if ($topic === '') {
            return null;
        }
        return new self(
            rtrim($env->get('NTFY_URL', 'https://ntfy.sh'), '/'),
            $topic,
            $env->get('NTFY_TOKEN'),
            $env->get('APP_URL'),
        );
    }

    /** @param list<string> $tags ntfy tags / emoji shortcodes, e.g. "rotating_light" */
    public function send(string $title, string $message, int $priority = 3, array $tags = []): void
    {
        $payload = array_filter([
            'topic' => $this->topic,
            'title' => $title,
            'message' => $message,
            'priority' => $priority,
            'tags' => $tags,
            'click' => $this->clickUrl,
        ], static fn ($value): bool => $value !== '' && $value !== []);

        $headers = ['Content-Type: application/json'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        $handle = curl_init($this->serverUrl);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'OVH-Domain-Monitor/1.0',
        ]);
        $response = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($response === false) {
            throw new RuntimeException('ntfy request failed: ' . $error);
        }
        if ($code >= 400) {
            $data = json_decode((string) $response, true);
            throw new RuntimeException(sprintf('ntfy returned HTTP %d. %s', $code, $data['error'] ?? ''));
        }
    }
}
