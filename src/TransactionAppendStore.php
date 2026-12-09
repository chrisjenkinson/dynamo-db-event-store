<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore;

use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\DomainEventStream;
use Broadway\EventStore\EventStore;

/** @internal */
final class TransactionAppendStore implements EventStore
{
    /**
     * @param \Closure(DomainEventStream): list<TransactWriteItem> $prepare
     * @param (\Closure(): void)|null $onCommitted
     */
    public function __construct(
        private readonly DynamoDbEventStore $store,
        private readonly \Closure $prepare,
        private readonly ?\Closure $onCommitted
    ) {
    }

    public function append($id, DomainEventStream $eventStream): void
    {
        $actions = ($this->prepare)($eventStream);
        $this->store->appendWithTransaction($id, $eventStream, $actions);

        if (null !== $this->onCommitted && 0 !== $eventStream->getIterator()->count()) {
            ($this->onCommitted)();
        }
    }

    public function load($id): DomainEventStream
    {
        return $this->store->load($id);
    }

    public function loadFromPlayhead($id, int $playhead): DomainEventStream
    {
        return $this->store->loadFromPlayhead($id, $playhead);
    }
}
