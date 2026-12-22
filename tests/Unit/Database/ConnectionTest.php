<?php

declare(strict_types=1);

use OpenSearch\Client;
use PDPhilip\ElasticLens\Database\Connection;
use PDPhilip\OpenSearch\Exceptions\QueryException;
use PDPhilip\OpenSearch\OpenClient;

/**
 * Tests for Connection::extractSingleId() via reflection.
 *
 * extractSingleId() decides whether an OpenSearch update query targets a single
 * document by _id, allowing the driver to use the direct document update API
 * instead of updateByQuery (which opens a scroll context).
 *
 * If the driver ever changes its query shape and extractSingleId() silently
 * returns null, it will fall back to updateByQuery — reintroducing scroll
 * context exhaustion under concurrent workers.
 */
function callExtractSingleId(array $bodyQuery): ?string
{
    $connection = (new ReflectionClass(Connection::class))
        ->newInstanceWithoutConstructor();

    $method = new ReflectionMethod(Connection::class, 'extractSingleId');
    $method->setAccessible(true);

    return $method->invoke($connection, $bodyQuery);
}

it('extracts _id from a plain term query', function () {
    $query = ['term' => ['_id' => 'abc']];

    expect(callExtractSingleId($query))->toBe('abc');
});

it('extracts _id from a term query with array value form', function () {
    $query = ['term' => ['_id' => ['value' => 'abc']]];

    expect(callExtractSingleId($query))->toBe('abc');
});

it('extracts _id from a single-must bool query', function () {
    $query = [
        'bool' => [
            'must' => [
                ['term' => ['_id' => 'abc']],
            ],
        ],
    ];

    expect(callExtractSingleId($query))->toBe('abc');
});

it('returns null when bool must contains multiple clauses', function () {
    $query = [
        'bool' => [
            'must' => [
                ['term' => ['_id' => 'abc']],
                ['term' => ['status' => 'active']],
            ],
        ],
    ];

    expect(callExtractSingleId($query))->toBeNull();
});

it('returns null when _id is in bool filter instead of must', function () {
    $query = [
        'bool' => [
            'filter' => [
                ['term' => ['_id' => 'abc']],
            ],
        ],
    ];

    expect(callExtractSingleId($query))->toBeNull();
});

it('returns null when query has no _id at all', function () {
    expect(callExtractSingleId([]))->toBeNull();
});

it('casts integer _id to string in plain term query', function () {
    $query = ['term' => ['_id' => 1569]];

    expect(callExtractSingleId($query))->toBe('1569');
});

it('casts integer _id to string in array value form', function () {
    $query = ['term' => ['_id' => ['value' => 1569]]];

    expect(callExtractSingleId($query))->toBe('1569');
});

it('casts integer _id to string in single-must bool query', function () {
    $query = [
        'bool' => [
            'must' => [
                ['term' => ['_id' => 1569]],
            ],
        ],
    ];

    expect(callExtractSingleId($query))->toBe('1569');
});

it('returns null when another bool clause narrows the query', function (string $clause) {
    $query = [
        'bool' => [
            'must' => [['term' => ['_id' => 'abc']]],
            $clause => [['term' => ['status' => 'active']]],
        ],
    ];

    expect(callExtractSingleId($query))->toBeNull();
})->with(['filter', 'must_not', 'should']);

function connectionWithClient(Client $client): Connection
{
    return new class($client) extends Connection
    {
        public function __construct(Client $client)
        {
            $this->connection = new OpenClient($client);
        }

        protected function run($query, $bindings, Closure $callback): mixed
        {
            return $callback($query, $bindings);
        }
    };
}

it('deletes a single document directly by _id', function (array $response, int $deleted) {
    $client = Mockery::mock(Client::class);
    $client->shouldNotReceive('deleteByQuery');
    $client->shouldReceive('delete')->once()->withArgs(fn (array $params) => $params == [
        'index' => 'tickets',
        'id' => '1569',
        'refresh' => true,
        'client' => ['ignore' => 404],
    ])->andReturn($response);

    $result = connectionWithClient($client)->delete([
        'index' => 'tickets',
        'body' => ['query' => ['term' => ['_id' => ['value' => 1569]]], 'size' => 10],
        'refresh' => true,
        'conflicts' => 'abort',
    ]);

    expect($result)->toBe(['deleted' => $deleted]);
})->with([
    'existing document' => [['result' => 'deleted'], 1],
    'already deleted document' => [['result' => 'not_found'], 0],
]);

it('keeps deleteByQuery for broader deletes', function () {
    $query = ['index' => 'tickets', 'body' => ['query' => ['term' => ['status' => 'closed']]]];
    $client = Mockery::mock(Client::class);
    $client->shouldNotReceive('delete');
    $client->shouldReceive('deleteByQuery')->once()->withArgs(fn (array $params) => $params === $query)
        ->andReturn(['deleted' => 3]);

    expect(connectionWithClient($client)->delete($query))->toBe(['deleted' => 3]);
});

it('keeps deleteByQuery when the index or _id is not safe in a url', function (string $index, string $id) {
    $query = ['index' => $index, 'body' => ['query' => ['term' => ['_id' => ['value' => $id]]]]];
    $client = Mockery::mock(Client::class);
    $client->shouldNotReceive('delete');
    $client->shouldReceive('deleteByQuery')->once()->andReturn(['deleted' => 1]);

    expect(connectionWithClient($client)->delete($query))->toBe(['deleted' => 1]);
})->with([
    'wildcard index' => ['tickets*', '1'],
    'several indexes' => ['tickets,chats', '1'],
    'parent path' => ['tickets', '..'],
    'space' => ['tickets', 'a b'],
    'slash' => ['tickets', 'a/b'],
    'empty' => ['tickets', ''],
]);

it('fails when the index is missing', function () {
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('delete')->andReturn(['error' => ['type' => 'index_not_found_exception'], 'status' => 404]);

    connectionWithClient($client)->delete([
        'index' => 'tickets',
        'body' => ['query' => ['term' => ['_id' => ['value' => 1]]]],
    ]);
})->throws(QueryException::class, 'index_not_found_exception');
