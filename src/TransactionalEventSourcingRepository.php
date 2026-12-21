<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore;

use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\AggregateRoot;
use Broadway\Domain\DomainEventStream;
use Broadway\Domain\DomainMessage;
use Broadway\EventHandling\EventBus;
use Broadway\EventSourcing\AggregateFactory\AggregateFactory;
use Broadway\EventSourcing\EventSourcingRepository;
use Broadway\EventSourcing\EventStreamDecorator;
use Broadway\EventStore\EventStore;
use Broadway\Repository\Repository;

final class TransactionalEventSourcingRepository implements Repository
{
    private readonly EventSourcingRepository $repository;

    /** @param EventStreamDecorator[] $eventStreamDecorators */
    public function __construct(
        private readonly DynamoDbEventStore $eventStore,
        private readonly EventBus $eventBus,
        private readonly string $aggregateClass,
        private readonly AggregateFactory $aggregateFactory,
        private readonly array $eventStreamDecorators = []
    ) {
        $this->repository = $this->repositoryFor($eventStore);
    }

    public function load(mixed $id): AggregateRoot
    {
        return $this->repository->load($id);
    }

    public function save(AggregateRoot $aggregate): void
    {
        $this->repository->save($aggregate);
    }

    /**
     * @param list<TransactWriteItem>|(callable(DomainEventStream<DomainMessage>): list<TransactWriteItem>) $actions
     * @param (callable(): void)|null $onCommitted
     */
    public function saveWithTransaction(AggregateRoot $aggregate, array|callable $actions, ?callable $onCommitted = null): void
    {
        $prepare = is_callable($actions) ? \Closure::fromCallable($actions) : static fn (DomainEventStream $stream): array => $actions;
        $store = new TransactionAppendStore($this->eventStore, $prepare, null === $onCommitted ? null : \Closure::fromCallable($onCommitted));
        $this->repositoryFor($store)->save($aggregate);
    }

    /** @param EventStore<mixed> $store */
    private function repositoryFor(EventStore $store): EventSourcingRepository
    {
        return new EventSourcingRepository($store, $this->eventBus, $this->aggregateClass, $this->aggregateFactory, $this->eventStreamDecorators);
    }
}
