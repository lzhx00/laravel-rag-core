<?php

return [
    // Chat LLM: any server with an OpenAI-style API (Ollama, vLLM, LM Studio, OpenAI itself).
    'chat_base_url'  => env('CHAT_BASE_URL', 'http://localhost:11434/v1'),
    'chat_api_key'   => env('CHAT_API_KEY', ''),
    'chat_model'     => env('CHAT_MODEL', 'llama3'),
    // The model that picks keywords out of a question. Keep it the same as the chat model on a
    // small GPU, or both get loaded.
    'chat_keyword_model' => env('CHAT_KEYWORD_MODEL', env('CHAT_MODEL', 'llama3')),
    // How much a thinking model (qwen3, gpt-5, …) thinks before it answers: none, low, medium,
    // high. Empty sends nothing and leaves it to the model. Thinking counts towards the reply's
    // length limit and, on Ollama, towards the model's context. A server or model that does not
    // take the setting is asked again without it.
    'chat_reasoning_effort' => env('CHAT_REASONING_EFFORT', ''),
    // The same for short helper calls: picking keywords, rag:eval --judge, and what a host project
    // sends with LLMClient::keywordReasoningEffort(). These have a small length limit that
    // thinking would use up, leaving no answer; "none" turns thinking off. Empty sends nothing.
    'chat_keyword_reasoning_effort' => env('CHAT_KEYWORD_REASONING_EFFORT', 'none'),
    // Seconds to wait for the chat model. For a streamed answer: seconds with nothing arriving.
    'chat_timeout'   => (int) env('CHAT_TIMEOUT', 300),

    // Embedding
    'embed_base_url' => env('EMBED_BASE_URL', 'http://localhost:11434/v1'),
    'embed_api_key'  => env('EMBED_API_KEY', ''),
    // Must be a model that handles the documents' language: English-only models such as
    // nomic-embed-text give unrelated Chinese sentences the same vector. Changing the model
    // means re-ingesting, and QDRANT_VECTOR_SIZE has to match its output size.
    'embed_model'    => env('EMBED_MODEL', 'bge-m3'),

    // Vector DB (Qdrant)
    'vector_collection'  => env('VECTOR_COLLECTION', 'rag'),
    'qdrant_base_url'    => env('QDRANT_BASE_URL', 'http://localhost:6333'),
    'qdrant_api_key'     => env('QDRANT_API_KEY', ''),
    'qdrant_vector_size' => (int) env('QDRANT_VECTOR_SIZE', 1024),

    // Retrieval
    // Passages that match none of the question's identifiers or keywords need at least this vector
    // similarity to be used; when none qualify the answer is "not in the documents". The right
    // value depends on the embedding model, so measure before setting it. 0 turns the check off.
    'min_score' => (float) env('RAG_MIN_SCORE', 0),

    // Take keywords and identifiers from the question and look for passages that contain them,
    // besides searching by vector similarity. Off leaves vector similarity alone.
    'keyword_search' => (bool) env('RAG_KEYWORD_SEARCH', true),
    // How many passages a question may bring into the prompt at most (a request can override it).
    // Passages that contain the question's identifiers or keywords come first, the rest follow
    // by similarity. More passages find more, but a small model loses the answer among them.
    'top_k' => (int) env('RAG_TOP_K', 15),

    // When the best passages point at one document, give the model the whole document if it is
    // short, otherwise the chapter the best passage is in, instead of that passage alone.
    // Needs documents ingested since passages record their order and chapter.
    'expand_context' => (bool) env('RAG_EXPAND_CONTEXT', true),

    // Questions and feedback (needs the rag_queries table: php artisan migrate)
    // Every question and its answer is recorded, so the answer can be judged later by its id.
    'log_queries' => (bool) env('RAG_LOG_QUERIES', true),
    // An answer marked correct (or corrected) is given to the model as its first reference when a
    // new question is close enough to the one it answered.
    'verified_answers' => (bool) env('RAG_VERIFIED_ANSWERS', true),
    // "Close enough": similarity between the two questions. Questions that name different numbers
    // or codes never count, whatever their similarity. Measured with bge-m3 on 33 rewordings and
    // 32 different questions on the same topics, after that check: 0.84 matched 29 rewordings and
    // let in 2 different questions, 0.88 matched 22 and let in the same 2 (both scored above 0.9:
    // "X1" against "X1 Pro", 病假 against 事假). Depends on the embedding model.
    'verified_min_score' => (float) env('RAG_VERIFIED_MIN_SCORE', 0.84),

    // How many characters of retrieved passages go into the prompt, best-ranked first.
    //
    // The default fits a model with a 4,096-token context, which is what Ollama gives a model
    // unless told otherwise (2,500 Chinese characters are roughly 2,300 tokens, leaving room for
    // the question and the answer). Raise it only for a model whose context is larger: a server
    // that receives more than the model can read drops part of the prompt without any error.
    // More is not always better, either; a small model given many passages overlooks the answer
    // more often.
    'max_context_chars' => (int) env('RAG_MAX_CONTEXT_CHARS', 2500),

    // Document processing
    // How PDFs are read:
    //   layout  Poppler's pdftohtml reports where each piece of text sits, its size and boldness.
    //           Paragraphs, headings (by size or boldness), table rows and two-column pages come
    //           from that, and headers and footers repeated on every page are left out. A PDF it
    //           cannot read or finds no text in is read as with "text".
    //   text    pdftotext's plain text, with headings and line breaks guessed from the text alone.
    // PDFs ingested before a change here keep their passages until they are ingested again.
    'pdf_reader'   => env('RAG_PDF_READER', 'layout'),
    // Path to Poppler's pdftohtml (same package as pdftotext). Empty reads PDFs as with "text".
    'pdftohtml_bin' => env('PDFTOHTML_BIN', 'pdftohtml'),
    // Path to Poppler's pdftotext, used to read PDFs. If it is missing the PHP parser is used
    // instead, which returns nothing for some fonts and needs far more memory on large files.
    // Set it to an absolute path when the web server's PATH does not include it; empty disables it.
    'pdftotext_bin' => env('PDFTOTEXT_BIN', 'pdftotext'),

    // OCR, for image files (png, jpg, jpeg, bmp, webp, tif, tiff) and for PDF pages that have no
    // text of their own: a whole scan, or scanned pages inside a document that otherwise has text.
    // A PDF is judged page by page; a page with text is read as it is and never goes through OCR.
    //   none       off; an image or a whole scan is rejected with a message saying it needs OCR, and
    //              a PDF with some pages without text is ingested with a warning naming those pages.
    //   vision     an OCR-capable vision model behind an OpenAI-style chat API (OCR_MODEL below).
    //              The more accurate choice, clearly so on poor scans and photos, but slow: tens of
    //              seconds a page on a laptop GPU. A model can also leave text out without any
    //              error; only a page it was cut off on is reported.
    //   tesseract  the Tesseract program on this machine. A few seconds a page on a CPU, with
    //              more wrong characters. Needs the language data for the documents installed,
    //              and its "osd" data to turn a sideways or upside-down page the right way up
    //              (without it such a page is read as it lies, and the ingest carries a warning).
    //   a class    the name of a class implementing Lzhx00\RagCore\Ocr\OcrEngine.
    'ocr_driver' => env('OCR_DRIVER', 'none'),

    // Seconds allowed for one page.
    'ocr_timeout' => (int) env('OCR_TIMEOUT', 300),

    // Scanned PDFs are turned into page images with Poppler's pdftoppm (same package as pdftotext).
    'pdftoppm_bin' => env('PDFTOPPM_BIN', 'pdftoppm'),
    'ocr_pdf_dpi'  => (int) env('OCR_PDF_DPI', 200),

    // vision driver. Defaults to the chat server.
    'ocr_base_url' => env('OCR_BASE_URL', env('CHAT_BASE_URL', 'http://localhost:11434/v1')),
    'ocr_api_key'  => env('OCR_API_KEY', env('CHAT_API_KEY', '')),
    'ocr_model'    => env('OCR_MODEL', 'glm-ocr'),
    // The instruction sent with each image. "Text Recognition:" is the one glm-ocr is trained on.
    'ocr_prompt'     => env('OCR_PROMPT', 'Text Recognition:'),
    'ocr_max_tokens' => (int) env('OCR_MAX_TOKENS', 4096),
    // Images wider than this many pixels are scaled down before they are sent (needs PHP's GD
    // extension). An A4 page at 1,000 pixels is about 1,850 tokens to glm-ocr; at full scan
    // resolution it fills a 4,096-token context and the answer is cut off. 0 sends images as they are.
    'ocr_image_width' => (int) env('OCR_IMAGE_WIDTH', 1000),

    // tesseract driver. Languages are joined with "+"; chi_tra is Traditional Chinese.
    'tesseract_bin'      => env('TESSERACT_BIN', 'tesseract'),
    'tesseract_lang'     => env('TESSERACT_LANG', 'chi_tra+eng'),
    // Folder holding the .traineddata files (osd among them), when they are not in Tesseract's own folder.
    'tesseract_data_dir' => env('TESSERACT_DATA_DIR', ''),

    // Text documents are cut into passages along their headings and paragraphs. A passage is
    // closed at the next paragraph once it has this many characters.
    'chunk_chars' => (int) env('RAG_CHUNK_CHARS', 400),
    'excel_summary_max_chars' => (int) env('EXCEL_SUMMARY_MAX_CHARS', 2000),
    'excel_row_max_chars'     => (int) env('EXCEL_ROW_MAX_CHARS', 1500),

    // A file in which no text is found (a picture without text, a blank scan, an image with OCR
    // off) is stored as one record holding only its name, so it can still be found by name; the
    // ingest succeeds with a warning and IngestResult::$fileOnly set. Off: such a file fails.
    'index_files_without_text' => (bool) env('RAG_INDEX_FILES_WITHOUT_TEXT', true),

    // Store one extra passage per document listing its chapters.
    'outline' => (bool) env('RAG_OUTLINE', true),

    // The documents folder. A file given by name alone, to rag:ingest or to ingestFile(), is looked
    // for here; rag:ingest without a file ingests everything in it; rag:install creates it.
    // A full path given to either is used as it is. Relative to the project root unless absolute.
    'documents_dir' => env('RAG_DOCUMENTS_DIR', 'storage/app/documents'),

    // Seconds an ingest waits for another ingest on the same collection before giving up.
    'ingest_lock_wait' => (int) env('RAG_INGEST_LOCK_WAIT', 10),
];
