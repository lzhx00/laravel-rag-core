<?php

namespace Lzhx00\RagCore\Exceptions;

/**
 * A service the package depends on could not be reached or answered with an error: the chat
 * model, the embedding model, the vector DB. The same call may succeed later.
 */
class ServiceException extends RagException {}
