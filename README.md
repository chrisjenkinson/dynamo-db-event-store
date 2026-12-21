# DynamoDB Event Store

A PHP event store implementation for [Broadway](https://github.com/broadway/broadway) using Amazon DynamoDB as the persistence layer.

## Overview

This library provides a Broadway-compatible event store backed by AWS DynamoDB, allowing you to build event-sourced applications with DynamoDB as your event storage. It handles the serialization, normalization, and querying of domain events stored in DynamoDB.

## Features

- 🏗️ **Event Sourcing**: Full support for Broadway's event store interface
- 📊 **DynamoDB Integration**: Uses async-aws/dynamo-db for non-blocking DynamoDB operations
- 🔄 **Event Management**: Create, read, and manage event streams by aggregate ID
- 🎯 **Playhead Support**: Query events from a specific playhead (event version)
- ✅ **Type Safety**: Strict PHP typing throughout
- 🧪 **Well Tested**: Includes comprehensive unit tests with mutation testing

## Requirements

- PHP 8.1 or higher within PHP 8.x (`^8.1` in Composer)
- Broadway `^2.4.0` or `^3.0.0` (PHP 8.2 or higher for Broadway 3)
- Async AWS DynamoDB client (1.3.0+ or 3.0.0+)

## Installation

Install the package via Composer:

```bash
composer require chrisjenkinson/dynamo-db-event-store
```

## Quick Start

### Setup

First, create and configure the DynamoDB event store:

```php
use AsyncAws\DynamoDb\DynamoDbClient;
use chrisjenkinson\DynamoDbEventStore\DynamoDbEventStore;
use chrisjenkinson\DynamoDbEventStore\DomainMessageNormalizer;
use chrisjenkinson\DynamoDbEventStore\InputBuilder;
use chrisjenkinson\DynamoDbEventStore\JsonDecoder;
use chrisjenkinson\DynamoDbEventStore\JsonEncoder;
use Broadway\Serializer\SimpleInterfaceSerializer;

// Initialize DynamoDB client
$client = new DynamoDbClient([
    'region' => 'us-east-1',
]);

// Create the event store
$inputBuilder = new InputBuilder();
$normalizer = new DomainMessageNormalizer(
    new SimpleInterfaceSerializer(),
    new SimpleInterfaceSerializer(),
    new JsonEncoder(),
    new JsonDecoder()
);

$eventStore = new DynamoDbEventStore(
    $client,
    $inputBuilder,
    $normalizer,
    'events-table', // DynamoDB table name
    aggregateConsistentReads: false, // set true for strongly consistent aggregate reads
    replayPageSize: 1000 // batch size used internally by visitEvents()
);

// Create the table (if it doesn't exist)
$eventStore->createTable();
```

### Table Schema

The event store automatically creates a DynamoDB table with the following structure:

- **Partition Key**: `Id` (String) - The aggregate ID
- **Sort Key**: `Playhead` (Number) - The event version number
- **Billing Mode**: Pay-per-request

Additional attributes written to each event row:

- **Feed** (String) - Always `all`; used as the partition key of the global replay index
- **GlobalPosition** (Number) - Monotonically increasing, assigned in the same transaction as the event

A Global Secondary Index (`Feed-GlobalPosition-index`) on `Feed` (HASH) + `GlobalPosition` (RANGE) enables ordered cross-aggregate replay.

### Usage

#### Append Events

```php
use Broadway\Domain\DomainEventStream;

$eventStream = new DomainEventStream([
    // your domain events
]);

$eventStore->append($aggregateId, $eventStream);
```

#### Save an Aggregate with Additional DynamoDB Actions

Use `TransactionalEventSourcingRepository` with the same event bus, aggregate
class, factory, and decorators you would pass to Broadway. Its ordinary
`load()` and `save()` methods still use Broadway.

```php
use Broadway\Domain\DomainEventStream;
use chrisjenkinson\DynamoDbEventStore\TransactionalEventSourcingRepository;

$repository = new TransactionalEventSourcingRepository(
    $eventStore, $eventBus, MyAggregate::class, $aggregateFactory, $decorators
);

$repository->saveWithTransaction(
    $aggregate,
    fn (DomainEventStream $stream) => $projectionWrites->prepareActions($stream),
    fn () => $projectionWrites->confirmCommitted()
);
```

Pass a list of Async AWS `TransactWriteItem` objects directly if you already
have the actions. Otherwise, the preparation callback receives the exact
stream after Broadway's decorators run. Prepare or stage the actions without
executing them. The optional acknowledgement runs after DynamoDB confirms the
transaction and before Broadway publishes the stream. Use it only for local
bookkeeping and do not throw from it. A failure in acknowledgement or
publication cannot roll back the committed writes.

If the decorated stream is empty and preparation supplies actions, the save
throws `LogicException`. An empty stream without actions writes nothing and
does not call the acknowledgement. DynamoDB allows 100 actions. The counter
update uses one action, leaving at most 99 event and caller actions. Larger
appends throw `LengthException` before any DynamoDB write. The transaction must
target distinct items in the same AWS account and Region.

A rejected transaction does not acknowledge or publish. Only a cancellation
reason that identifies a failed event put condition is translated to
Broadway's `DuplicatePlayheadException`. Caller condition failures and
unclassified cancellations remain DynamoDB errors. Broadway drains the
aggregate's uncommitted events before appending; after a failed save, recover
using a fresh aggregate rather than saving the same instance again.

#### Load Events

```php
// Load all events for an aggregate
$eventStream = $eventStore->load($aggregateId);

// Load events from a specific playhead onwards
$eventStream = $eventStore->loadFromPlayhead($aggregateId, $playhead);
```

#### Visit Events

```php
use Broadway\EventStore\Management\Criteria;

$eventStore->visitEvents(new Criteria(), $eventVisitor);
```

Events visible in the replay index are visited in `GlobalPosition` order.

#### Load Replay Pages

```php
use Broadway\EventStore\Management\Criteria;

$page = $eventStore->loadReplayPageAfterGlobalPosition(Criteria::create(), $checkpoint, 500);

foreach ($page->events() as $event) {
    $projector->apply($event->message());
}

$checkpoint = $page->lastProcessedGlobalPosition();
$hasMore    = $page->hasMore();
```

`$limit` is a bound on examined replay rows, not emitted events. When callers supply event-type criteria without aggregate-root criteria, we filter stored `Type` metadata before payload deserialization. We do not deserialize known nonmatching event types. We still fully deserialize matching events and propagate malformed-payload errors. The checkpoint is after every examined row, including pages with no emitted events; DynamoDB continuation state is available through `hasMore()`.

## Replay Ordering

Aggregate streams are ordered by `Playhead`. Each append reads the counter
with a strongly consistent base-table read and updates it conditionally in the
same transaction as the event puts and any additional actions. An aborted
append does not advance the counter. If DynamoDB reports a failed condition or
overlapping transaction on the counter and no other action failed, the append
retries from a fresh read, with at most four attempts in total.

To upgrade an existing installation, pause legacy writers and wait for their
in-flight appends to finish before resuming writes on the new version. Do not
run both allocators against the same counter: DynamoDB can reject a legacy
counter update that overlaps a new transaction, even for unrelated aggregates.
Grant event writers `dynamodb:GetItem` access for the counter read before
resuming writes.

Global positions reflect base-table transaction commit order only once all
writers use the new allocation path in the same AWS Region and all in-flight
legacy appends have finished. The counter key and stored events are unchanged.
Existing positions and historical gaps are not repaired.

Cross-aggregate replay uses the eventually consistent `Feed-GlobalPosition-index`.
A higher position can become visible before a lower one. A live replay that
advances its checkpoint past a not-yet-visible event can still miss that event.
This is not a gap-free live replay guarantee.

## Read Consistency

Aggregate stream reads (`load`, `loadFromPlayhead`) use eventually consistent reads by default. Pass `aggregateConsistentReads: true` to the constructor for strongly consistent aggregate reads:

```php
$eventStore = new DynamoDbEventStore($client, $inputBuilder, $normalizer, 'table', aggregateConsistentReads: true);
```

Global replay reads (`visitEvents`, `loadReplayPageAfterGlobalPosition`) are always eventually consistent — DynamoDB Global Secondary Indexes do not support strongly consistent reads.

`visitEvents()` drains replay pages using a constructor-configurable `replayPageSize`, which defaults to `1000`.

## Core Components

- **DynamoDbEventStore**: Main event store implementation
- **DomainMessageNormalizer**: Handles serialization/deserialization of domain events
- **InputBuilder**: Constructs DynamoDB query inputs
- **JsonEncoder/JsonDecoder**: JSON serialization utilities

## Testing

The project includes comprehensive tests:

```bash
# Run all tests
composer run tests

# Run specific test suites
composer run phpunit          # Unit tests
composer run phpstan          # Static analysis
composer run infection        # Mutation testing
```

### Continuous Integration

We run PHPUnit and PHPStan on PHP 8.1 through 8.5. We run mutation testing separately on PHP 8.3, with Xdebug and DynamoDB Local, and explicitly resolve Infection from the `^0.35.0` release series.

Infection remains a development dependency. We retain older version alternatives so contributors can install development dependencies on PHP 8.1 and 8.2. Consumers of this library do not install its development dependencies.

The mutation job runs `composer run-script infection -- --threads=1`. We use one worker because the integration tests recreate a shared DynamoDB table. We record the mutation results in the CI log without enforcing a minimum mutation score.

## Development

### Code Quality

This project maintains high code quality standards:

- **PHPUnit**: Unit testing
- **PHPStan**: Static type checking
- **Easy Coding Standard**: Code style enforcement
- **Infection**: Mutation testing for test coverage validation

### Scripts

```bash
# Run complete test suite
composer run tests

# Run individual checks
composer run phpunit
composer run phpstan
composer run infection
```

## Architecture

The event store follows Broadway's EventStore interface and includes event management capabilities. Events are serialized to JSON and stored in DynamoDB with metadata, allowing for complete event replay and reconstruction of aggregate state.

## License

This project is licensed under the GNU General Public License v3.0. See LICENSE file for details.

## Author

Chris Jenkinson

## Related Projects

- [Broadway](https://github.com/broadway/broadway) - Event sourcing framework for PHP
- [Async AWS SDK](https://github.com/async-aws/async-aws) - Non-blocking AWS SDK for PHP
