<?php

declare(strict_types=1);

namespace PDPhilip\ElasticLens\Database;

use PDPhilip\OpenSearch\Connection as BaseConnection;
use PDPhilip\OpenSearch\Exceptions\QueryException;
use RuntimeException;

/**
 * Extends the pdphilip/opensearch Connection to avoid unnecessary scroll context
 * creation during model saves.
 *
 * The base driver's update() uses updateByQuery whenever body.query is present,
 * which is always the case with Eloquent's performUpdate() pattern:
 *   where($primaryKey, $id)->update($dirty)
 *
 * updateByQuery uses OpenSearch's scroll API internally. Under concurrent workers
 * each processing batches of IndexableBuild saves, scroll contexts quickly accumulate
 * and hit the 500-context limit.
 *
 * When the query targets a single document by _id, this override uses the direct
 * document update API instead (POST /{index}/_update/{id}), which opens no scroll
 * context at all.
 *
 * delete() does the same. deleteByQuery deletes the version its search returned, so
 * a document written since the last refresh fails with a 409 version conflict, and
 * one created since then is not found at all. A direct delete has neither problem.
 * It does not find documents behind a multi-index alias or with custom routing.
 */
class Connection extends BaseConnection
{
    public function update($query, $bindings = []): mixed
    {
        if (isset($query['body']['query'])) {
            $directId = $this->extractSingleId($query['body']['query']);

            if ($directId !== null) {
                $directQuery = [
                    'index' => $query['index'],
                    'id' => $directId,
                    'body' => array_intersect_key($query['body'], array_flip(['script', 'doc'])),
                ];

                if (isset($query['refresh'])) {
                    $directQuery['refresh'] = $query['refresh'];
                }

                $response = $this->run($directQuery, $bindings, $this->connection->update(...));

                // processUpdate() expects ['updated' => int] (updateByQuery format).
                // Direct document update returns ['result' => 'updated'|'noop'|...].
                return ['updated' => in_array($response['result'] ?? '', ['updated', 'noop']) ? 1 : 0];
            }
        }

        $updateMethod = isset($query['body']['query']) ? 'updateByQuery' : 'update';

        return $this->run($query, $bindings, $this->connection->$updateMethod(...));
    }

    public function delete($query, $bindings = [])
    {
        /** @var array $dsl The driver documents $query as a string but passes an array. */
        $dsl = $query;
        $directId = $this->extractSingleId($dsl['body']['query'] ?? []);

        if ($directId === null || ! $this->canDeleteDirectly($dsl['index'], $directId)) {
            return parent::delete($query, $bindings);
        }

        $directQuery = [
            'index' => $dsl['index'],
            'id' => $directId,
            // An already deleted document is not an error, see below.
            'client' => ['ignore' => 404],
        ];

        if (isset($dsl['refresh'])) {
            $directQuery['refresh'] = $dsl['refresh'];
        }

        $response = $this->run($directQuery, $bindings, $this->connection->client()->delete(...));

        // The ignored 404 can also mean that the index itself is missing.
        if (! isset($response['result'])) {
            throw new QueryException(new RuntimeException((string) json_encode($response)), $directQuery);
        }

        // processDelete() expects ['deleted' => int] (deleteByQuery format).
        return ['deleted' => $response['result'] === 'deleted' ? 1 : 0];
    }

    /**
     * A direct delete puts the index and the _id in the url. It cannot target several
     * indexes, and an _id such as '..' or 'a b' can resolve to something else.
     */
    private function canDeleteDirectly(string $index, string $id): bool
    {
        return strpbrk($index, '*,') === false && preg_match('/^[A-Za-z0-9_-]+$/D', $id) === 1;
    }

    /**
     * Returns the document _id if the query targets exactly one document by _id,
     * or null for any other query (which still needs updateByQuery or deleteByQuery).
     */
    private function extractSingleId(array $bodyQuery): ?string
    {
        // {"term": {"_id": "some-id"}}
        if (isset($bodyQuery['term']['_id'])) {
            $id = $bodyQuery['term']['_id'];
            $value = is_array($id) ? ($id['value'] ?? null) : $id;

            return $value !== null ? (string) $value : null;
        }

        // {"bool": {"must": [{"term": {"_id": "some-id"}}]}}
        // Any other bool clause narrows the query, so the _id alone is not enough.
        if (
            isset($bodyQuery['bool']['must'])
            && count($bodyQuery['bool']) === 1
            && count($bodyQuery['bool']['must']) === 1
            && isset($bodyQuery['bool']['must'][0]['term']['_id'])
        ) {
            $id = $bodyQuery['bool']['must'][0]['term']['_id'];
            $value = is_array($id) ? ($id['value'] ?? null) : $id;

            return $value !== null ? (string) $value : null;
        }

        return null;
    }
}
