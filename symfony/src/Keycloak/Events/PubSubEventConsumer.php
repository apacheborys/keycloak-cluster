<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\EventHandling;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pulls Keycloak events from the Pub/Sub subscription the gcp-pubsub transport fills (TASK-065), over REST, and
 * hands each body to the bundle's KeycloakEventHandler, as the webhook route does. A message is acknowledged only
 * after it was handled. Stand only: it talks to the emulator without credentials; a real deployment uses Google's
 * client library (google/cloud-pubsub) with Application Default Credentials.
 *
 * It also checks the transport's contract: the eventId attribute is the envelope id, and the ordering key the
 * user id.
 */
final readonly class PubSubEventConsumer implements QueueEventConsumer
{
    public function __construct(
        private HttpClientInterface $http,
        private KeycloakEventHandler $handler,
        private LoggerInterface $logger,
        #[Autowire(env: 'KEYCLOAK_EVENTS_PUBSUB_ENDPOINT')]
        private string $endpoint,
        #[Autowire(env: 'KEYCLOAK_EVENTS_PUBSUB_SUBSCRIPTION')]
        private string $subscription,
    ) {}

    public function name(): string
    {
        return 'Pub/Sub';
    }

    public function consumeOnce(int $waitSeconds = 1): array
    {
        $pulled = $this->call('pull', ['maxMessages' => 10, 'returnImmediately' => true]);
        $messages = is_array($pulled['receivedMessages'] ?? null) ? $pulled['receivedMessages'] : [];
        $summary = ['received' => 0, 'dispatched' => 0, 'duplicates' => 0, 'refused' => 0, 'contract' => []];
        foreach ($messages as $received) {
            $ackId = is_array($received) ? ($received['ackId'] ?? null) : null;
            if (!is_string($ackId) || !is_array($received['message'] ?? null)) {
                continue;
            }

            ++$summary['received'];
            $message = $received['message'];
            $body = base64_decode(is_string($message['data'] ?? null) ? $message['data'] : '', true);
            $body = $body === false ? '' : $body;
            $summary['contract'] = [...$summary['contract'], ...$this->contractProblems($body, $message)];
            try {
                $handling = $this->handler->handleBody($body);
                ++$summary[$handling === EventHandling::Dispatched ? 'dispatched' : 'duplicates'];
            } catch (EnvelopeException $exception) {
                ++$summary['refused'];
                $this->logger->warning('Pub/Sub message is not a Keycloak event envelope: {error}', [
                    'error' => $exception->getMessage(),
                    'message_id' => $message['messageId'] ?? null,
                ]);
            }

            $this->call('acknowledge', ['ackIds' => [$ackId]]);
        }

        if ($summary['received'] === 0 && $waitSeconds > 0) {
            usleep(min($waitSeconds, 1) * 1_000_000);
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function call(string $action, array $payload): array
    {
        $url = sprintf('%s/v1/%s:%s', $this->endpoint, $this->subscription, $action);
        $response = $this->http->request('POST', $url, ['json' => $payload, 'timeout' => 10]);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException(sprintf('Pub/Sub %s: HTTP %d', $action, $response->getStatusCode()));
        }

        return $response->toArray();
    }

    /**
     * @param array<mixed> $message
     *
     * @return list<string>
     */
    private function contractProblems(string $body, array $message): array
    {
        try {
            $envelope = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($envelope)) {
            return [];
        }

        $problems = [];
        $attributes = is_array($message['attributes'] ?? null) ? $message['attributes'] : [];
        $eventId = $attributes['eventId'] ?? null;
        $id = $envelope['id'] ?? null;
        if ($eventId !== $id) {
            $problems[] = sprintf(
                'eventId attribute %s for envelope %s',
                is_string($eventId) ? $eventId : 'missing',
                is_string($id) ? $id : '?',
            );
        }

        $key = $message['orderingKey'] ?? null;
        $userId = $envelope['userId'] ?? null;
        if (is_string($userId) && $key !== $userId) {
            $problems[] = sprintf('ordering key %s for user %s', is_string($key) ? $key : 'missing', $userId);
        }

        return $problems;
    }
}
