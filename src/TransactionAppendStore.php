<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore;

use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\DomainEventStream;
use Broadway\Domain\DomainMessage;
use Broadway\EventStore\EventStore;

/**
 * @internal
 * @implements EventStore<mixed>
 */
final class TransactionAppendStore implements EventStore
{
    /**
     * @param \Closure(DomainEventStream<DomainMessage>): list<TransactWriteItem> $prepare
     * @param (\Closure(): void)|null $onCommitted
     */
    public function __construct(
        private readonly DynamoDbEventStore $store,
        private readonly \Closure $prepare,
        private readonly ?\Closure $onCommitted
    ) {
    }

    /** @param DomainEventStream<DomainMessage> $eventStream */
    public function append($id, DomainEventStream $eventStream): void
    {
        $actions = ($this->prepare)($eventStream);
        $this->store->appendWithTransaction($id, $eventStream, $actions);

        if (null !== $this->onCommitted && 0 !== $eventStream->getIterator()->count()) {
            ($this->onCommitted)();
        }
    }

    /** @return DomainEventStream<DomainMessage> */
    public function load($id): DomainEventStream
    {
        return $this->store->load($id);
    }

    /** @return DomainEventStream<DomainMessage> */
    public function loadFromPlayhead($id, int $playhead): DomainEventStream
    {
        return $this->store->loadFromPlayhead($id, $playhead);
    }
}
