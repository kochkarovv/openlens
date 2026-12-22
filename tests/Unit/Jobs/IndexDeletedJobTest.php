<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use PDPhilip\ElasticLens\Jobs\IndexDeletedJob;
use PDPhilip\ElasticLens\Tests\Fixtures\Indexes\IndexedTestInvoice;
use PDPhilip\OpenSearch\Exceptions\QueryException;

afterEach(function () {
    IndexedTestInvoice::$throwOnConstruct = null;
});

function versionConflict(string $reason): QueryException
{
    return new QueryException(new Exception(json_encode([
        'version_conflicts' => 1,
        'failures' => [[
            'index' => 'indexable_builds',
            'cause' => ['type' => 'version_conflict_engine_exception', 'reason' => $reason],
            'status' => 409,
        ]],
    ])));
}

it('retries later when the delete hits a version conflict', function (string $reason) {
    IndexedTestInvoice::$throwOnConstruct = versionConflict($reason);
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->once()->with(5);

    (new IndexDeletedJob(IndexedTestInvoice::class, 1))->setJob($queueJob)->handle();
})->with([
    'stale version (SUPERVISOR-1MG)' => '[abc]: version conflict, required seqNo [1], primary term [1]. current document has seqNo [8] and primary term [1]',
    'already deleted' => '[abc]: version conflict, required seqNo [1], primary term [1]. but no document was found',
]);

it('still fails on other search errors', function () {
    IndexedTestInvoice::$throwOnConstruct = new QueryException(new Exception('mapper_parsing_exception'));
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldNotReceive('release');

    (new IndexDeletedJob(IndexedTestInvoice::class, 1))->setJob($queueJob)->handle();
})->throws(QueryException::class, 'mapper_parsing_exception');
