<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\EventHandling;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use AsyncAws\Sqs\SqsClient;
use AsyncAws\Sqs\ValueObject\Message;
use JsonException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads Keycloak events from the SQS queue the aws-sqs transport fills (TASK-064) and hands each body to the
 * bundle's KeycloakEventHandler: the same parse, dedupe and dispatch as the webhook route. A message is deleted only
 * after it was handled, so a failing listener leaves it for SQS to deliver again. A body that is not an envelope is
 * deleted and logged: it would fail every time.
 *
 * It also checks the transport's contract: the eventId attribute is the envelope id, and on a FIFO queue the
 * message group is the user id.
 */
final readonly class SqsEventConsumer
{
    public function __construct(
        private SqsClient $sqs,
        private KeycloakEventHandler $handler,
        private LoggerInterface $logger,
        #[Autowire(env: 'KEYCLOAK_EVENTS_SQS_QUEUE_URL')]
        private string $queueUrl,
    ) {}

    /**
     * @return array{received: int, dispatched: int, duplicates: int, refused: int, contract: list<string>}
     */
    public function consumeOnce(int $waitSeconds = 1): array
    {
        $result = $this->sqs->receiveMessage([
            'QueueUrl' => $this->queueUrl,
            'MaxNumberOfMessages' => 10,
            'WaitTimeSeconds' => $waitSeconds,
            'MessageAttributeNames' => ['All'],
            'MessageSystemAttributeNames' => ['MessageGroupId', 'MessageDeduplicationId'],
        ]);
        $summary = ['received' => 0, 'dispatched' => 0, 'duplicates' => 0, 'refused' => 0, 'contract' => []];
        foreach ($result->getMessages() as $message) {
            ++$summary['received'];
            $body = (string) $message->getBody();
            $summary['contract'] = [...$summary['contract'], ...$this->contractProblems($body, $message)];
            try {
                $handling = $this->handler->handleBody($body);
                ++$summary[$handling === EventHandling::Dispatched ? 'dispatched' : 'duplicates'];
            } catch (EnvelopeException $exception) {
                ++$summary['refused'];
                $this->logger->warning('SQS message is not a Keycloak event envelope: {error}', [
                    'error' => $exception->getMessage(),
                    'message_id' => $message->getMessageId(),
                ]);
            }

            $this->sqs->deleteMessage([
                'QueueUrl' => $this->queueUrl,
                'ReceiptHandle' => $message->getReceiptHandle(),
            ]);
        }

        return $summary;
    }

    /**
     * @return list<string>
     */
    private function contractProblems(string $body, Message $message): array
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
        $eventId = ($message->getMessageAttributes()['eventId'] ?? null)?->getStringValue();
        $id = $envelope['id'] ?? null;
        if ($eventId !== $id) {
            $problems[] = sprintf(
                'eventId attribute %s for envelope %s',
                $eventId ?? 'missing',
                is_string($id) ? $id : '?',
            );
        }

        $group = $message->getAttributes()['MessageGroupId'] ?? null;
        $userId = $envelope['userId'] ?? null;
        if (str_ends_with($this->queueUrl, '.fifo') && is_string($userId) && $group !== $userId) {
            $problems[] = sprintf('message group %s for user %s', $group ?? 'missing', $userId);
        }

        return $problems;
    }
}
