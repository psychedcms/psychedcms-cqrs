<?php

declare(strict_types=1);

namespace PsychedCms\Cqrs\Mercure;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

final readonly class MercureNotifier
{
    public function __construct(
        private HubInterface $hub,
    ) {
    }

    /**
     * @param string|string[] $topics
     * @param array<string, mixed> $data
     */
    public function publish(string|array $topics, array $data): void
    {
        $this->hub->publish(new Update(
            topics: (array) $topics,
            data: json_encode($data, \JSON_THROW_ON_ERROR),
        ));
    }
}
