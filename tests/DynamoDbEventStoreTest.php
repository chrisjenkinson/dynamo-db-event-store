<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore\Tests;

use AsyncAws\Core\Configuration;
use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\TransactionCanceledException;
use AsyncAws\DynamoDb\Result\GetItemOutput;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use AsyncAws\DynamoDb\ValueObject\TransactWriteItem;
use Broadway\Domain\DomainEventStream;
use Broadway\Domain\DomainMessage;
use Broadway\Domain\Metadata;
use Broadway\EventStore\EventStreamNotFoundException;
use Broadway\EventStore\Exception\DuplicatePlayheadException;
use Broadway\EventStore\Testing\EventStoreTest;
use Broadway\Serializer\SimpleInterfaceSerializer;
use chrisjenkinson\DynamoDbEventStore\DomainMessageNormalizer;
use chrisjenkinson\DynamoDbEventStore\DynamoDbEventStore;
use chrisjenkinson\DynamoDbEventStore\InputBuilder;
use chrisjenkinson\DynamoDbEventStore\JsonDecoder;
use chrisjenkinson\DynamoDbEventStore\JsonEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DynamoDbEventStoreTest extends EventStoreTest
{
    private TestAggregateId $aggregateId;

    private DynamoDbClient $client;

    /**
     * @dataProvider idDataProvider
     * @param mixed $id
     */
    public function test_it_does_nothing_when_appending_an_empty_event_stream($id): void
    {
        $this->expectException(EventStreamNotFoundException::class);

        $this->eventStore->append($id, new DomainEventStream([]));

        $this->eventStore->load($id);
    }

    public function test_it_persists_global_position_metadata_for_each_event(): void
    {
        $this->eventStore->append($this->aggregateId, new DomainEventStream([
            $this->buildDomainMessage(0),
            $this->buildDomainMessage(1),
        ]));

        foreach ([0 => '1', 1 => '2'] as $playhead => $position) {
            $item = $this->read((string) $this->aggregateId, $playhead);

            self::assertSame('all', $item['Feed']->getS());
            self::assertSame($position, $item['GlobalPosition']->getN());
        }
    }

    public function test_it_does_not_translate_a_cancellation_without_reasons_to_duplicate_playhead(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{}'),
            new MockResponse('{"__type":"TransactionCanceledException","message":"unclassified"}', ['http_code' => 400]),
        ]);
        $client = new DynamoDbClient([
            'region' => 'us-east-1',
            'accessKeyId' => 'fake',
            'accessKeySecret' => 'fake',
        ], null, $http);
        $eventStore = $this->createEventStoreWithClient($client);

        $this->expectException(TransactionCanceledException::class);

        $eventStore->append($this->aggregateId, new DomainEventStream([
            $this->buildDomainMessage(0),
        ]));
    }

    public function test_a_stale_writer_retries_after_the_other_writer_commits(): void
    {
        $this->eventStore->append($this->aggregateId, new DomainEventStream([$this->buildDomainMessage(0)]));
        $otherId = new TestAggregateId('other-writer');
        $otherStream = new DomainEventStream([
            DomainMessage::recordNow((string) $otherId, 0, new Metadata([]), new TestEvent($otherId)),
        ]);

        $client = $this->createPartialMock(DynamoDbClient::class, ['getItem', 'transactWriteItems']);
        $client->expects(self::exactly(2))->method('getItem')->willReturnCallback(function ($request) use ($otherId, $otherStream): GetItemOutput {
            $snapshot = $this->client->getItem($request);
            if ('1' === $snapshot->getItem()['Value']->getN()) {
                $this->eventStore->append($otherId, $otherStream);
                self::assertSame([], $this->read((string) $this->aggregateId, 1));
            }

            return $snapshot;
        });
        $client->expects(self::exactly(2))->method('transactWriteItems')->willReturnCallback($this->client->transactWriteItems(...));

        $this->createEventStoreWithClient($client)->append($this->aggregateId, new DomainEventStream([
            $this->buildDomainMessage(1),
        ]));

        self::assertSame('1', $this->read((string) $this->aggregateId, 0)['GlobalPosition']->getN());
        self::assertSame('2', $this->read((string) $otherId, 0)['GlobalPosition']->getN());
        self::assertSame('3', $this->read((string) $this->aggregateId, 1)['GlobalPosition']->getN());
        self::assertSame('3', $this->read('_counter', 0)['Value']->getN());
    }

    /** @return iterable<string, array{string}> */
    public static function counterContentionReasons(): iterable
    {
        yield 'stale counter value' => ['ConditionalCheckFailed'];
        yield 'overlapping counter write' => ['TransactionConflict'];
    }

    #[DataProvider('counterContentionReasons')]
    public function test_counter_contention_stops_after_four_attempts(string $reason): void
    {
        $responses = [];
        for ($position = 1; $position <= 4; ++$position) {
            $responses[] = new MockResponse('{"Item":{"Value":{"N":"' . $position . '"}}}');
            $responses[] = new MockResponse(
                '{"__type":"TransactionCanceledException","CancellationReasons":[{"Code":"None"},{"Code":"' . $reason . '"}]}',
                ['http_code' => 400]
            );
        }
        $http = new MockHttpClient($responses);
        $eventStore = $this->createEventStoreWithClient(new DynamoDbClient([
            'region' => 'us-east-1',
            'accessKeyId' => 'fake',
            'accessKeySecret' => 'fake',
        ], null, $http));

        try {
            $eventStore->append($this->aggregateId, new DomainEventStream([$this->buildDomainMessage(0)]));
            self::fail('The transaction never committed');
        } catch (TransactionCanceledException $exception) {
            self::assertSame($reason, $exception->getCancellationReasons()[1]->getCode());
            self::assertSame(8, $http->getRequestsCount());
        }
    }

    /** @return iterable<string, array{bool, class-string<\Throwable>}> */
    public static function mixedRejections(): iterable
    {
        yield 'event condition' => [true, DuplicatePlayheadException::class];
        yield 'caller condition' => [false, TransactionCanceledException::class];
    }

    /** @param class-string<\Throwable> $expected */
    #[DataProvider('mixedRejections')]
    public function test_does_not_retry_a_stale_counter_with_another_failed_condition(bool $eventFailure, string $expected): void
    {
        $reasons = [
            ['Code' => $eventFailure ? 'ConditionalCheckFailed' : 'None'],
            ['Code' => $eventFailure ? 'None' : 'ConditionalCheckFailed'],
            ['Code' => 'ConditionalCheckFailed'],
        ];
        $http = new MockHttpClient([
            new MockResponse('{"Item":{"Value":{"N":"1"}}}'),
            new MockResponse(json_encode([
                '__type' => 'TransactionCanceledException',
                'CancellationReasons' => $reasons,
            ], \JSON_THROW_ON_ERROR), ['http_code' => 400]),
        ]);
        $eventStore = $this->createEventStoreWithClient(new DynamoDbClient([
            'region' => 'us-east-1',
            'accessKeyId' => 'fake',
            'accessKeySecret' => 'fake',
        ], null, $http));
        $condition = new TransactWriteItem(['ConditionCheck' => [
            'TableName' => 'table',
            'Key' => ['Id' => new AttributeValue(['S' => 'test-guard']), 'Playhead' => new AttributeValue(['N' => '0'])],
            'ConditionExpression' => 'attribute_exists(Id)',
        ]]);

        $this->expectException($expected);
        try {
            $eventStore->appendWithTransaction($this->aggregateId, new DomainEventStream([$this->buildDomainMessage(0)]), [$condition]);
        } finally {
            self::assertSame(2, $http->getRequestsCount());
        }
    }

    /** @return array<string, AttributeValue> */
    private function read(string $id, int $playhead): array
    {
        return $this->client->getItem([
            'TableName' => 'table',
            'Key' => [
                'Id' => new AttributeValue(['S' => $id]),
                'Playhead' => new AttributeValue(['N' => (string) $playhead]),
            ],
            'ConsistentRead' => true,
        ])->getItem();
    }

    protected function setUp(): void
    {
        $this->aggregateId = new TestAggregateId('aggregate-id');

        $this->client = new DynamoDbClient(Configuration::create([
            'endpoint'        => (string) getenv('DYNAMODB_ENDPOINT'),
            'accessKeyId'     => (string) getenv('DYNAMODB_ACCESS_KEY_ID'),
            'accessKeySecret' => (string) getenv('DYNAMODB_SECRET_ACCESS_KEY'),
        ]));

        $this->eventStore = $this->createEventStoreWithClient($this->client, true);
    }

    private function createEventStoreWithClient(DynamoDbClient $client, bool $createTable = false): DynamoDbEventStore
    {
        $inputBuilder            = new InputBuilder();
        $domainMessageNormalizer = new DomainMessageNormalizer(new SimpleInterfaceSerializer(), new SimpleInterfaceSerializer(), new JsonEncoder(), new JsonDecoder());
        $eventStore              = new DynamoDbEventStore($client, $inputBuilder, $domainMessageNormalizer, 'table');

        if ($createTable) {
            $eventStore->deleteTable();
            $eventStore->createTable();
        }

        return $eventStore;
    }

    private function buildDomainMessage(int $playhead): DomainMessage
    {
        return DomainMessage::recordNow((string) $this->aggregateId, $playhead, new Metadata([]), new TestEvent($this->aggregateId));
    }
}
