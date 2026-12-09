<?php

declare(strict_types=1);

namespace chrisjenkinson\DynamoDbEventStore\Tests;

use AsyncAws\Core\Configuration;
use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\TransactionCanceledException;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use Broadway\Domain\DomainEventStream;
use Broadway\Domain\DomainMessage;
use Broadway\Domain\Metadata;
use Broadway\EventStore\EventStreamNotFoundException;
use Broadway\EventStore\Testing\EventStoreTest;
use Broadway\Serializer\SimpleInterfaceSerializer;
use chrisjenkinson\DynamoDbEventStore\DomainMessageNormalizer;
use chrisjenkinson\DynamoDbEventStore\DynamoDbEventStore;
use chrisjenkinson\DynamoDbEventStore\InputBuilder;
use chrisjenkinson\DynamoDbEventStore\JsonDecoder;
use chrisjenkinson\DynamoDbEventStore\JsonEncoder;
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
            $item = $this->client->getItem([
                'TableName' => 'table',
                'Key' => [
                    'Id' => new AttributeValue(['S' => (string) $this->aggregateId]),
                    'Playhead' => new AttributeValue(['N' => (string) $playhead]),
                ],
                'ConsistentRead' => true,
            ])->getItem();

            self::assertSame('all', $item['Feed']->getS());
            self::assertSame($position, $item['GlobalPosition']->getN());
        }
    }

    public function test_it_does_not_translate_a_cancellation_without_reasons_to_duplicate_playhead(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"Attributes":{"Value":{"N":"1"}}}'),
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
