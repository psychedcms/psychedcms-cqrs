<?php

declare(strict_types=1);

namespace PsychedCms\Cqrs\EventSubscriber;

use PsychedCms\Cqrs\Mercure\MercureNotifier;
use PsychedCms\Elasticsearch\Message\IndexContentMessage;
use PsychedCms\Elasticsearch\Message\ReindexAllMessage;
use PsychedCms\Elasticsearch\Message\RemoveContentMessage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

final readonly class MercurePublishSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private MercureNotifier $notifier,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageHandledEvent::class => 'onMessageHandled',
        ];
    }

    public function onMessageHandled(WorkerMessageHandledEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        match (true) {
            $message instanceof IndexContentMessage => $this->notifier->publish(
                $this->contentTopic($message->entityClass, $message->entityId),
                [
                    'event' => 'content.indexed',
                    'entityClass' => $message->entityClass,
                    'entityId' => $message->entityId,
                ],
            ),
            $message instanceof RemoveContentMessage => $this->notifier->publish(
                $this->contentTopic($message->entityClass, $message->entityId),
                [
                    'event' => 'content.removed',
                    'entityClass' => $message->entityClass,
                    'entityId' => $message->entityId,
                ],
            ),
            $message instanceof ReindexAllMessage => $this->notifier->publish(
                $this->reindexTopic($message->entityClass),
                [
                    'event' => 'content.reindex_completed',
                    'entityClass' => $message->entityClass,
                ],
            ),
            default => null,
        };
    }

    private function contentTopic(string $entityClass, int|string $entityId): string
    {
        return sprintf('/content/%s/%s', $this->shortName($entityClass), $entityId);
    }

    private function reindexTopic(string $entityClass): string
    {
        return sprintf('/content/%s/reindex', $this->shortName($entityClass));
    }

    private function shortName(string $entityClass): string
    {
        $parts = explode('\\', $entityClass);

        return lcfirst(end($parts));
    }
}
