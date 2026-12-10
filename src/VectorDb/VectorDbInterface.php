<?php

namespace Lzhx00\RagCore\VectorDb;

interface VectorDbInterface
{
    /** Get or create a collection. Returns the identifier the other methods take. */
    public function getOrCreateCollection(string $name): string;

    /** Whether the collection is there, without creating it. */
    public function collectionExists(string $name): bool;

    /**
     * @param  array<int,float>    $queryEmbedding
     * @param  array<string,mixed> $where
     * @return array{documents: array, metadatas: array, scores: array} one inner list per query; scores are similarities, higher is closer
     */
    public function queryByVector(
        string $collectionId,
        array  $queryEmbedding,
        int    $topK = 15,
        array  $where = []
    ): array;

    /**
     * The passages closest to the embedding among those whose text, or whose file name
     * (source_file), contains one of the keywords.
     *
     * @param  string[]            $keywords
     * @param  array<int,float>    $queryEmbedding
     * @return array{documents: array, metadatas: array, scores: array}
     */
    public function queryByKeywords(
        string $collectionId,
        array  $keywords,
        array  $queryEmbedding,
        int    $topK = 15,
        array  $extraWhere = []
    ): array;

    /**
     * Every passage matching $where, in no particular order and without ranking. A list value
     * matches a passage that has any of its entries.
     *
     * @return array<int, array{text: string, metadata: array}>
     */
    public function fetchByWhere(string $collectionId, array $where, int $limit = 500): array;

    /**
     * How many passages the collection holds for each value of a metadata field. Passages that
     * do not have the field are left out.
     *
     * @return array<int|string,int> value => number of passages
     */
    public function countByField(string $collectionId, string $field): array;

    /** Delete all data in the collection (drop + recreate). */
    public function clearCollection(string $name): void;

    /**
     * @param array<int, array{text?:string, embedding:array<int,float>, metadata?:array, id?:int|string}> $items
     */
    public function add(string $collectionId, array $items): void;

    /**
     * Delete the passages that match every condition in $where and none in $whereNot.
     * Returns how many were deleted.
     *
     * @param  array<string,mixed> $where
     * @param  array<string,mixed> $whereNot
     */
    public function deleteByWhere(string $collectionId, array $where, array $whereNot = []): int;
}
