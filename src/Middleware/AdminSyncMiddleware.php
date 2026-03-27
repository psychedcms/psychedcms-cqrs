<?php

declare(strict_types=1);

namespace PsychedCms\Cqrs\Middleware;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final readonly class AdminSyncMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        // Don't act when the worker is consuming a message
        if ($envelope->last(ReceivedStamp::class) !== null) {
            return $stack->next()->handle($envelope, $stack);
        }

        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null && $request->headers->get('X-Client-Type') === 'admin') {
            $envelope = $envelope->with(new TransportNamesStamp(['sync']));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
