<?php

namespace Lzhx00\RagCore\Rag;

/** One piece of a document the model was given to answer from. */
final class RagSource
{
    /**
     * @param string      $file        the document's name, as given at ingest
     * @param string      $section     the headings the text sits under, outermost first; empty when unknown
     * @param string      $scope       passage: one stored passage. document, section, neighbours: the best
     *                                 passage widened to its whole document, its chapter, or the passages around it
     * @param float|null  $similarity  vector similarity to the question, when the search reported one
     * @param int|null    $chunkIndex  the passage's position in its document (of the best passage, when widened)
     * @param array       $metadata    everything stored with the passage
     */
    public function __construct(
        public readonly string $file,
        public readonly string $section,
        public readonly string $text,
        public readonly string $scope = 'passage',
        public readonly ?float $similarity = null,
        public readonly ?int   $chunkIndex = null,
        public readonly array  $metadata = [],
    ) {}

    public function toArray(): array
    {
        return [
            'file'        => $this->file,
            'section'     => $this->section,
            'scope'       => $this->scope,
            'similarity'  => $this->similarity,
            'chunk_index' => $this->chunkIndex,
            'text'        => $this->text,
        ];
    }
}
