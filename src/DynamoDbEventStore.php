<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore;

use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\TransactionCanceledException;
use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\DomainEventStream;
use Broadway\Domain\DomainMessage;
use Broadway\EventStore\EventStreamNotFoundException;
use Broadway\EventStore\EventVisitor;
use Broadway\EventStore\Exception\DuplicatePlayheadException;
use Broadway\EventStore\Management\Criteria;

final class DynamoDbEventStore implements DynamoDbEventStoreInterface
{
    private const MAX_APPEND_ATTEMPTS = 4;

    public function __construct(
        private readonly DynamoDbClient $client,
        private readonly InputBuilder $inputBuilder,
        private readonly DomainMessageNormalizer $domainMessageNormalizer,
        private readonly string $table,
        private readonly bool $aggregateConsistentReads = false,
        private readonly int $replayPageSize = 1000
    ) {
    }

    /** @return DomainEventStream<DomainMessage> */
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

    /** @return DomainEventStream<DomainMessage> */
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

    /** @param DomainEventStream<DomainMessage> $eventStream */
    public function append($id, DomainEventStream $eventStream): void
    {
        $this->appendWithTransaction($id, $eventStream, []);
    }

    /**
     * @param mixed $id
     * @param DomainEventStream<DomainMessage> $eventStream
     * @param list<TransactWriteItem> $actions
     */
    public function appendWithTransaction($id, DomainEventStream $eventStream, array $actions): void
    {
        $id = (string) $id;

        $events = $eventStream->getIterator();
        $eventCount = $events->count();
        $transactionSize = $eventCount + count($actions) + 1;
        if ($transactionSize > 100) {
            throw new \LengthException('A DynamoDB append allows at most 99 event and caller actions plus the counter update.');
        }

        if (0 === $eventCount) {
            if ([] !== $actions) {
                throw new \LogicException('Cannot append transaction actions without events.');
            }

            return;
        }

        $normalizedEvents = [];
        foreach ($events as $domainMessage) {
            $normalizedEvents[] = $this->domainMessageNormalizer->normalize($domainMessage);
        }

        for ($attempt = 1; ; ++$attempt) {
            $counter = $this->client->getItem($this->inputBuilder->buildReadGlobalCounterInput($this->table))->getItem();
            $value = ($counter['Value'] ?? null)?->getN();
            $current = null === $value ? null : (int) $value;
            $position = $current ?? 0;
            $transactItems = [];

            foreach ($normalizedEvents as $event) {
                $event['globalPosition'] = ++$position;
                $event['feed'] = 'all';
                $transactItems[] = $this->inputBuilder->buildTransactPutItem($this->table, $event);
            }

            $transactItems = [
                ...$transactItems,
                ...$actions,
                $this->inputBuilder->buildAdvanceGlobalCounter($this->table, $current, $position),
            ];

            try {
                $this->client->transactWriteItems($this->inputBuilder->buildTransactWriteItemsInput($transactItems))->resolve();

                return;
            } catch (TransactionCanceledException $exception) {
                $reasons = $exception->getCancellationReasons();
                if (count($reasons) !== $transactionSize) {
                    throw $exception;
                }

                $counterIndex = $transactionSize - 1;
                $counterCode = $reasons[$counterIndex]->getCode();
                $counterOnly = 'ConditionalCheckFailed' === $counterCode || 'TransactionConflict' === $counterCode;
                for ($index = 0; $index < $counterIndex; ++$index) {
                    $code = $reasons[$index]->getCode();
                    if ($index < $eventCount && 'ConditionalCheckFailed' === $code) {
                        throw new DuplicatePlayheadException($eventStream, $exception);
                    }
                    $counterOnly = $counterOnly && 'None' === $code;
                }

                if (!$counterOnly || $attempt >= self::MAX_APPEND_ATTEMPTS) {
                    throw $exception;
                }

                usleep(random_int(0, 1000 << ($attempt - 1)));
            }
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
