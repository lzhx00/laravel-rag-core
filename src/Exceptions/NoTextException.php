<?php

namespace Lzhx00\RagCore\Exceptions;

/**
 * Nothing readable was found in a document: a picture without text, a blank scan, OCR turned off.
 * With RAG_INDEX_FILES_WITHOUT_TEXT on (the default) the ingest stores the file by its name instead
 * of throwing this.
 */
class NoTextException extends DocumentException
{
}
