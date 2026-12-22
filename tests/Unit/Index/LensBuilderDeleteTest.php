<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenSearch\Client;
use PDPhilip\ElasticLens\Jobs\IndexDeletedJob;
use PDPhilip\ElasticLens\Tests\Fixtures\Indexes\IndexedTestTicket;
use PDPhilip\OpenSearch\OpenClient;

it('deletes the index document by model id without searching for it', function () {
    $index = (new IndexedTestTicket)->getTable();
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('search')->once()
        ->withArgs(fn (array $params) => $params['index'] === 'indexable_builds')
        ->andReturn(['took' => 1, 'timed_out' => false, 'hits' => ['total' => ['value' => 0], 'hits' => []]]);
    $client->shouldReceive('delete')->once()
        ->withArgs(fn (array $params) => $params['index'] === $index && $params['id'] === '7')
        ->andReturn(['result' => 'deleted']);

    $connection = DB::connection('opensearch');
    $connection->options()->add('bypass_map_validation', true);
    (new ReflectionProperty($connection, 'connection'))->setValue($connection, new OpenClient($client));

    (new IndexDeletedJob(IndexedTestTicket::class, 7))->handle();
});
