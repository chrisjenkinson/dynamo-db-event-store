<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore\Tests;

use AsyncAws\Core\Configuration;
use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\TransactionCanceledException;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\DomainEventStream;
use Broadway\Domain\DomainMessage;
use Broadway\Domain\Metadata;
use Broadway\EventHandling\EventListener;
use Broadway\EventHandling\SimpleEventBus;
use Broadway\EventSourcing\AggregateFactory\PublicConstructorAggregateFactory;
use Broadway\EventSourcing\EventSourcedAggregateRoot;
use Broadway\EventSourcing\EventStreamDecorator;
use Broadway\EventStore\Exception\DuplicatePlayheadException;
use Broadway\Serializer\SimpleInterfaceSerializer;
use chrisjenkinson\DynamoDbEventStore\DomainMessageNormalizer;
use chrisjenkinson\DynamoDbEventStore\DynamoDbEventStore;
use chrisjenkinson\DynamoDbEventStore\InputBuilder;
use chrisjenkinson\DynamoDbEventStore\JsonDecoder;
use chrisjenkinson\DynamoDbEventStore\JsonEncoder;
use chrisjenkinson\DynamoDbEventStore\TransactionalEventSourcingRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TransactionalEventSourcingRepositoryTest extends TestCase
{
    private const EVENTS = 'transaction-test-events';
    private const PROJECTIONS = 'transaction-test-projections';

    private DynamoDbClient $client;
    private DynamoDbEventStore $store;
    private DynamoDbEventStore $projections;

    protected function setUp(): void
    {
        $this->client = new DynamoDbClient(Configuration::create([
            'endpoint' => (string) getenv('DYNAMODB_ENDPOINT'),
            'accessKeyId' => (string) getenv('DYNAMODB_ACCESS_KEY_ID'),
            'accessKeySecret' => (string) getenv('DYNAMODB_SECRET_ACCESS_KEY'),
        ]));
        $serializer = new SimpleInterfaceSerializer();
        $normalizer = new DomainMessageNormalizer($serializer, $serializer, new JsonEncoder(), new JsonDecoder());
        $this->store = new DynamoDbEventStore($this->client, new InputBuilder(), $normalizer, self::EVENTS, aggregateConsistentReads: true);
        $this->projections = new DynamoDbEventStore($this->client, new InputBuilder(), $normalizer, self::PROJECTIONS);
        $this->store->createTable();
        $this->projections->createTable();
    }

    protected function tearDown(): void
    {
        $this->store->deleteTable();
        $this->projections->deleteTable();
    }

    public function test_prepares_from_the_decorated_stream_and_commits_before_acknowledging_and_publishing(): void
    {
        $decorator = new class implements EventStreamDecorator {
            /** @var DomainEventStream<DomainMessage> */
            public DomainEventStream $decorated;

            /**
             * @param DomainEventStream<DomainMessage> $eventStream
             * @return DomainEventStream<DomainMessage>
             */
            public function decorateForWrite(string $aggregateType, string $aggregateIdentifier, DomainEventStream $eventStream): DomainEventStream
            {
                $messages = [];
                foreach ($eventStream as $message) {
                    $messages[] = $message->andMetadata(new Metadata(['projection' => 'prepared']));
                }

                return $this->decorated = new DomainEventStream($messages);
            }
        };
        $prepared = null;
        $steps = [];
        $repository = $this->repository(function (DomainMessage $published) use (&$steps, &$prepared): void {
            self::assertSame($prepared, $published);
            self::assertSame(['projection' => 'prepared'], $this->store->load('aggregate')->getIterator()->current()->getMetadata()->serialize());
            self::assertSame('prepared', $this->read(self::PROJECTIONS, 'projection')['State']->getS());
            $steps[] = 'published';
        }, [$decorator]);

        $repository->saveWithTransaction($this->aggregate(), function (DomainEventStream $stream) use ($decorator, &$prepared, &$steps): array {
            self::assertSame($decorator->decorated, $stream);
            self::assertSame([], $this->read(self::PROJECTIONS, 'projection'));
            $prepared = $stream->getIterator()->current();
            self::assertInstanceOf(DomainMessage::class, $prepared);
            self::assertSame(['projection' => 'prepared'], $prepared->getMetadata()->serialize());
            $steps[] = 'prepared';

            return [$this->projectionPut('projection', 'prepared')];
        }, function () use (&$steps): void {
            self::assertNotEmpty($this->read(self::EVENTS, 'aggregate'));
            self::assertSame('prepared', $this->read(self::PROJECTIONS, 'projection')['State']->getS());
            $steps[] = 'acknowledged';
        });

        self::assertSame(['prepared', 'acknowledged', 'published'], $steps);
    }

    public function test_rejected_caller_condition_leaves_event_and_projections_unchanged(): void
    {
        $this->client->transactWriteItems(['TransactItems' => [$this->projectionPut('existing', 'old')]])->resolve();
        $repository = $this->repository(static fn () => self::fail('Published a rejected transaction'));

        try {
            $repository->saveWithTransaction($this->aggregate(), [
                $this->projectionPut('new', 'new'),
                $this->projectionPut('existing', 'changed'),
            ], static fn () => self::fail('Acknowledged a rejected transaction'));
            self::fail('The caller condition should fail');
        } catch (TransactionCanceledException $exception) {
            self::assertSame('ConditionalCheckFailed', $exception->getCancellationReasons()[2]->getCode());
        }

        self::assertSame([], $this->read(self::EVENTS, 'aggregate'));
        self::assertSame([], $this->read(self::EVENTS, '_counter'));
        self::assertSame([], $this->read(self::PROJECTIONS, 'new'));
        self::assertSame('old', $this->read(self::PROJECTIONS, 'existing')['State']->getS());
    }

    public function test_event_playhead_conflict_does_not_write_or_publish_caller_actions(): void
    {
        $this->repository(static function (): void {})->save($this->aggregate());
        $repository = $this->repository(static fn () => self::fail('Published a duplicate event'));

        try {
            $repository->saveWithTransaction($this->aggregate(), [$this->projectionPut('new', 'new')], static fn () => self::fail('Acknowledged a rejected transaction'));
            self::fail('The event playhead should conflict');
        } catch (DuplicatePlayheadException $exception) {
            self::assertInstanceOf(TransactionCanceledException::class, $exception->getPrevious());
        }

        self::assertSame([], $this->read(self::PROJECTIONS, 'new'));
        self::assertSame('1', $this->read(self::EVENTS, '_counter')['Value']->getN());
    }

    public function test_empty_append_rejects_actions_from_the_preparation_callback(): void
    {
        $repository = $this->repository(static fn () => self::fail('Published an event on an empty append'));
        try {
            $repository->saveWithTransaction(new TransactionTestAggregate(), function (DomainEventStream $stream): array {
                self::assertSame([], iterator_to_array($stream));

                return [$this->projectionPut('new', 'new')];
            }, static fn () => self::fail('Acknowledged an empty append'));
            self::fail('Caller actions on an empty append should be rejected');
        } catch (\LogicException) {
            self::assertSame([], $this->read(self::PROJECTIONS, 'new'));
        }
    }

    public function test_empty_append_without_actions_does_not_acknowledge_a_commit(): void
    {
        $repository = $this->repository(static fn () => self::fail('Published an event on an empty append'));
        $repository->saveWithTransaction(new TransactionTestAggregate(), [], static fn () => self::fail('Acknowledged an empty append'));
        self::assertSame([], $this->read(self::EVENTS, '_counter'));
    }

    public function test_oversized_actions_are_rejected_even_without_events(): void
    {
        $repository = $this->repository(static fn () => self::fail('Published on an oversized append'));
        $actions = array_fill(0, 101, $this->projectionPut('unwritten', 'new'));

        $this->expectException(\LengthException::class);
        $repository->saveWithTransaction(new TransactionTestAggregate(), $actions, static fn () => self::fail('Acknowledged an oversized append'));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function actionCounts(): iterable
    {
        yield 'at the limit' => [98, true];
        yield 'over the limit' => [99, false];
    }

    #[DataProvider('actionCounts')]
    public function test_enforces_the_combined_action_limit_before_writing(int $callerActions, bool $commits): void
    {
        $actions = [];
        for ($index = 0; $index < $callerActions; ++$index) {
            $actions[] = $this->projectionPut('projection-' . $index, 'prepared');
        }

        $published = false;
        $repository = $this->repository(static function () use (&$published): void {
            $published = true;
        });

        try {
            $repository->saveWithTransaction($this->aggregate(), $actions);
            self::assertTrue($commits, 'An oversized append did not throw');
        } catch (\LengthException) {
            self::assertFalse($commits, 'An append at the limit was rejected');
            self::assertSame([], $this->read(self::EVENTS, '_counter'));
        }

        self::assertSame($commits, $published);
        self::assertSame($commits, [] !== $this->read(self::EVENTS, 'aggregate'));
        self::assertSame($commits, [] !== $this->read(self::PROJECTIONS, 'projection-' . ($callerActions - 1)));
    }

    private function aggregate(): TransactionTestAggregate
    {
        $aggregate = new TransactionTestAggregate();
        $aggregate->apply(new TestEvent(new TestAggregateId('aggregate')));

        return $aggregate;
    }

    /** @param list<EventStreamDecorator> $decorators */
    private function repository(callable $listener, array $decorators = []): TransactionalEventSourcingRepository
    {
        $bus = new SimpleEventBus();
        $bus->subscribe(new class(\Closure::fromCallable($listener)) implements EventListener {
            public function __construct(private readonly \Closure $listener)
            {
            }

            public function handle(DomainMessage $domainMessage): void
            {
                ($this->listener)($domainMessage);
            }
        });

        return new TransactionalEventSourcingRepository($this->store, $bus, TransactionTestAggregate::class, new PublicConstructorAggregateFactory(), $decorators);
    }

    private function projectionPut(string $id, string $state): TransactWriteItem
    {
        return new TransactWriteItem(['Put' => [
            'TableName' => self::PROJECTIONS,
            'Item' => $this->key($id) + ['State' => new AttributeValue(['S' => $state])],
            'ConditionExpression' => 'attribute_not_exists(Id)',
        ]]);
    }

    /** @return array<string, AttributeValue> */
    private function read(string $table, string $id): array
    {
        return $this->client->getItem(['TableName' => $table, 'Key' => $this->key($id), 'ConsistentRead' => true])->getItem();
    }

    /** @return array<string, AttributeValue> */
    private function key(string $id): array
    {
        return ['Id' => new AttributeValue(['S' => $id]), 'Playhead' => new AttributeValue(['N' => '0'])];
    }
}

final class TransactionTestAggregate extends EventSourcedAggregateRoot
{
    public function getAggregateRootId(): string
    {
        return 'aggregate';
    }
}
