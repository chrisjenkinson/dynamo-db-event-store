<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore;

use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\TransactionCanceledException;
use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\DomainEventStream;
use Broadway\EventStore\EventStreamNotFoundException;
use Broadway\EventStore\EventVisitor;
use Broadway\EventStore\Exception\DuplicatePlayheadException;
use Broadway\EventStore\Management\Criteria;

final class DynamoDbEventStore implements DynamoDbEventStoreInterface
{
    public function __construct(
        private readonly DynamoDbClient $client,
        private readonly InputBuilder $inputBuilder,
        private readonly DomainMessageNormalizer $domainMessageNormalizer,
        private readonly string $table,
        private readonly bool $aggregateConsistentReads = false,
        private readonly int $replayPageSize = 1000
    ) {
    }

    public function load($id): DomainEventStream
    {
        $id = (string) $id;

        $result = $this->client->query($this->inputBuilder->buildQueryInput($this->table, $id, $this->aggregateConsistentReads));

        if (0 === $result->getCount()) {
            throw new EventStreamNotFoundException(sprintf('Event stream not found for aggregate with id "%s" in table "%s"', $id, $this->table));
        }

        $events = [];

        foreach ($result->getItems() as $event) {
            $events[] = $this->domainMessageNormalizer->denormalize($event);
        }

        return new DomainEventStream($events);
    }

    public function loadFromPlayhead($id, int $playhead): DomainEventStream
    {
        $id = (string) $id;

        $result = $this->client->query($this->inputBuilder->buildQueryWithPlayheadInput($this->table, $id, $playhead, $this->aggregateConsistentReads));

        $events = [];

        foreach ($result->getItems() as $event) {
            $events[] = $this->domainMessageNormalizer->denormalize($event);
        }

        return new DomainEventStream($events);
    }

    public function append($id, DomainEventStream $eventStream): void
    {
        $this->appendWithTransaction($id, $eventStream, []);
    }

    /**
     * @param mixed $id
     * @param list<TransactWriteItem> $actions
     */
    public function appendWithTransaction($id, DomainEventStream $eventStream, array $actions): void
    {
        $id = (string) $id;

        $events = $eventStream->getIterator();
        $eventCount = $events->count();
        $transactionSize = $eventCount + count($actions);
        if ($transactionSize > 100) {
            throw new \LengthException('A DynamoDB transaction cannot contain more than 100 actions.');
        }

        if (0 === $eventCount) {
            if ([] !== $actions) {
                throw new \LogicException('Cannot append transaction actions without events.');
            }

            return;
        }

        $lastReservedPosition = (int) $this->client
            ->updateItem($this->inputBuilder->buildReserveGlobalPositionsInput($this->table, $eventCount))
            ->getAttributes()['Value']
            ->getN();

        $position = $lastReservedPosition - $eventCount + 1;

        $transactItems = [];

        foreach ($events as $domainMessage) {
            $normalized                   = $this->domainMessageNormalizer->normalize($domainMessage);
            $normalized['globalPosition'] = $position++;
            $normalized['feed']           = 'all';
            $transactItems[]              = $this->inputBuilder->buildTransactPutItem($this->table, $normalized);
        }

        foreach ($actions as $action) {
            $transactItems[] = $action;
        }

        try {
            $this->client->transactWriteItems($this->inputBuilder->buildTransactWriteItemsInput($transactItems))->resolve();
        } catch (TransactionCanceledException $exception) {
            $reasons = $exception->getCancellationReasons();
            if (count($reasons) === $transactionSize) {
                for ($index = 0; $index < $eventCount; ++$index) {
                    if ('ConditionalCheckFailed' === $reasons[$index]->getCode()) {
                        throw new DuplicatePlayheadException($eventStream, $exception);
                    }
                }
            }

            throw $exception;
        }
    }

    public function deleteTable(): void
    {
        $result = $this->client->tableNotExists($this->inputBuilder->buildDescribeTableInput($this->table));
        $result->resolve();

        if ($result->isSuccess()) {
            return;
        }

        $this->client->deleteTable($this->inputBuilder->buildDeleteTableInput($this->table));
    }

    public function createTable(): void
    {
        $this->client->createTable($this->inputBuilder->buildCreateTableInput($this->table));

        $this->client->tableExists($this->inputBuilder->buildDescribeTableInput($this->table))->wait();
    }

    public function visitEvents(Criteria $criteria, EventVisitor $eventVisitor): void
    {
        $checkpoint = 0;

        do {
            $page = $this->loadReplayPageAfterGlobalPosition($criteria, $checkpoint, $this->replayPageSize);

            foreach ($page->events() as $event) {
                $eventVisitor->doWithEvent($event->message());
            }

            $checkpoint = $page->lastProcessedGlobalPosition();
        } while ($page->hasMore());
    }

    public function loadReplayPageAfterGlobalPosition(Criteria $criteria, int $afterGlobalPosition, int $limit): ReplayPage
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Replay page limit must be at least 1.');
        }

        $lastProcessedGlobalPosition = $afterGlobalPosition;
        $events                      = [];
        $result                      = $this->client->query($this->inputBuilder->buildGlobalReplayInput($this->table, $afterGlobalPosition, $limit));
        $eventTypes                  = $criteria->getEventTypes();
        $prefilterByEventType        = [] !== $eventTypes && [] === $criteria->getAggregateRootTypes();

        foreach ($result->getItems(true) as $normalizedDomainMessage) {
            if ('_counter' === $normalizedDomainMessage['Id']->getS()) {
                continue;
            }

            $lastProcessedGlobalPosition = (int) $normalizedDomainMessage['GlobalPosition']->getN();

            if ($prefilterByEventType && isset($normalizedDomainMessage['Type'])) {
                $rawType = $normalizedDomainMessage['Type']->getS();

                if (is_string($rawType) && '' !== $rawType && !in_array($rawType, $eventTypes)) {
                    continue;
                }
            }

            $domainMessage = $this->domainMessageNormalizer->denormalize($normalizedDomainMessage);

            if ($criteria->isMatchedBy($domainMessage)) {
                $events[] = new ReplayEvent($domainMessage, $lastProcessedGlobalPosition);
            }
        }

        return new ReplayPage($events, $lastProcessedGlobalPosition, [] !== $result->getLastEvaluatedKey());
    }
}
