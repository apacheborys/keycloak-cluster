<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

use Closure;

/**
 * The webhook route's contract with keycloak-event-delivery's http transport (TDD-004 §4.9), checked with deliveries
 * signed here, as the transport signs them, so no Keycloak is needed: 200 dispatched, then duplicate for the same
 * event (also re-signed, as a retry is); 401 for a bad signature; 400 for a body that is no envelope; 413 above
 * 64 KiB. The same file is in the Symfony and Laravel apps (keycloak:events:webhook-check).
 */
final readonly class WebhookContractCheck
{
    private const int MAX_BODY_BYTES = 65_536;

    /**
     * @param Closure(string $body, array<string, string> $headers): array{0: int, 1: array<mixed>} $post sends a
     *        delivery to the route; returns the status and the decoded JSON answer
     * @param Closure(string $eventId): int $receivedCount how many times the app recorded the event
     */
    public function __construct(
        private Closure $post,
        private Closure $receivedCount,
        private string $secret,
        private string $realm,
    ) {
    }

    /**
     * @return list<array{name: string, expected_status: int, actual_status: int, expected: string, actual: string,
     *     ok: bool}>
     */
    public function run(string $userId): array
    {
        $now = time();
        $event = $this->envelope('user.updated', $userId);
        $signature = $this->sign($event, $now);
        $unknown = $this->envelope('user.stand_check', $userId);
        $large = $this->envelope('user.updated', $userId, str_repeat('x', self::MAX_BODY_BYTES));

        $results = [
            $this->expect('signed event', $event, $signature, 200, 'dispatched', $event, 1),
            $this->expect('same delivery again', $event, $signature, 200, 'duplicate', $event, 1),
            $this->expect('retry, signed again', $event, $this->sign($event, $now + 1), 200, 'duplicate', $event, 1),
            $this->expect('body changed after signing', $event . ' ', $signature, 401, 'signature_mismatch'),
            $this->expect('wrong secret', $event, $this->sign($event, $now, 'not-the-secret'), 401, 'signature_mismatch'),
            $this->expect('expired timestamp', $event, $this->sign($event, $now - 3600), 401, 'signature_expired'),
            $this->expect('timestamp from the future', $event, $this->sign($event, $now + 3600), 401, 'signature_from_the_future'),
            $this->expect('no signature', $event, null, 401, 'signature_malformed'),
            $this->expect('signed, not an envelope', '{"hello":"world"}', $this->sign('{"hello":"world"}', $now), 400, 'malformed_envelope'),
            $this->expect('over 64 KiB', $large, $this->sign($large, $now), 413, 'too_large'),
            $this->expect('unknown event type', $unknown, $this->sign($unknown, $now), 200, 'dispatched', $unknown, 1),
        ];

        return $results;
    }

    /**
     * @return array{name: string, expected_status: int, actual_status: int, expected: string, actual: string,
     *     ok: bool}
     */
    private function expect(
        string $name,
        string $body,
        ?string $signature,
        int $expectedStatus,
        string $expected,
        ?string $recordedEvent = null,
        int $expectedCount = 0,
    ): array {
        $headers = ['Content-Type' => 'application/json'];
        if ($signature !== null) {
            $headers['X-Keycloak-Signature'] = $signature;
        }
        [$status, $answer] = ($this->post)($body, $headers);
        $actual = $answer['status'] ?? $answer['error'] ?? '(no answer)';
        $actual = is_string($actual) ? $actual : '(no answer)';
        $ok = $status === $expectedStatus && $actual === $expected;
        if ($recordedEvent !== null) {
            $id = (string) json_decode($recordedEvent, true)['id'];
            $count = ($this->receivedCount)($id);
            $ok = $ok && $count === $expectedCount;
            $actual .= sprintf(' (recorded %d)', $count);
            $expected .= sprintf(' (recorded %d)', $expectedCount);
        }

        return [
            'name' => $name,
            'expected_status' => $expectedStatus,
            'actual_status' => $status,
            'expected' => $expected,
            'actual' => $actual,
            'ok' => $ok,
        ];
    }

    private function envelope(string $type, string $userId, ?string $padding = null): string
    {
        $envelope = [
            'specversion' => '1',
            'id' => self::uuid4(),
            'type' => $type,
            'source' => 'keycloak',
            'realm' => $this->realm,
            'occurredAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'userId' => $userId,
            'origin' => ['kind' => 'admin', 'keycloakType' => 'UPDATE:USER'],
        ];
        if ($padding !== null) {
            $envelope['padding'] = $padding;
        }

        return json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** `t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">`, as the transport signs. */
    private function sign(string $body, int $timestamp, ?string $secret = null): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $body, $secret ?? $this->secret));
    }

    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
