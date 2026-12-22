<?php

declare(strict_types=1);

namespace PDPhilip\ElasticLens\Jobs;

use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PDPhilip\ElasticLens\Index\LensBuilder;
use PDPhilip\OpenSearch\Exceptions\QueryException;

class IndexDeletedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const CONFLICT_RETRY_DELAY = 5;

    public function __construct(private $indexModel, private $modelId)
    {
        if (config('elasticlens.queue')) {
            $this->onQueue(config('elasticlens.queue'));
        }
    }

    /**
     * @throws Exception
     */
    public function handle(): void
    {
        try {
            $builder = new LensBuilder($this->indexModel);
            $builder->processDelete($this->modelId);
        } catch (QueryException $e) {
            // Search returns the last refreshed version of a document, so deleting one
            // that was just written or deleted fails with a 409 version_conflict.
            // Retry once the index has had time to refresh.
            if (str_contains($e->getMessage(), 'version_conflict')) {
                $this->release(self::CONFLICT_RETRY_DELAY);

                return;
            }
            throw $e;
        }
    }
}
