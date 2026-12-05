<?php

namespace Lzhx00\RagCore\Rag;

final class RagAnswer implements \Stringable
{
    /**
     * @param string      $text     the answer
     * @param RagSource[] $sources  what the model was given, best first; empty when nothing qualified
     * @param bool        $found    false when no passage qualified, or the model replied that the
     *                              documents do not mention it
     * @param int|null    $id       the record of this question and answer, for RagFeedback; null when
     *                              recording is off or failed
     */
    public function __construct(
        public readonly string $text,
        public readonly array  $sources = [],
        public readonly bool   $found = true,
        public readonly ?int   $id = null,
    ) {}

    public function withId(?int $id): self
    {
        return new self($this->text, $this->sources, $this->found, $id);
    }

    /**
     * Names of the documents the answer drew on, best first, without repeats.
     *
     * @return string[]
     */
    public function files(): array
    {
        return array_values(array_unique(array_map(fn(RagSource $source) => $source->file, $this->sources)));
    }

    public function toArray(): array
    {
        return [
            'id'      => $this->id,
            'answer'  => $this->text,
            'found'   => $this->found,
            'sources' => array_map(fn(RagSource $source) => $source->toArray(), $this->sources),
        ];
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
