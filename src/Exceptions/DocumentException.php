<?php

namespace Lzhx00\RagCore\Exceptions;

/**
 * The document itself cannot be ingested: an unsupported type, a file that cannot be read, no
 * text in it, a scan with OCR turned off. Trying again will not help; the file has to change.
 */
class DocumentException extends RagException {}
