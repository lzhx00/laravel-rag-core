<?php

namespace Lzhx00\RagCore;

use Illuminate\Support\ServiceProvider;
use Lzhx00\RagCore\Console\RagEval;
use Lzhx00\RagCore\Console\RagFeedbackCommand;
use Lzhx00\RagCore\Console\RagIngest;
use Lzhx00\RagCore\Console\RagInstall;
use Lzhx00\RagCore\Console\RagList;
use Lzhx00\RagCore\Console\RagQuery;
use Lzhx00\RagCore\Console\RagRemove;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Ocr\OcrEngine;
use Lzhx00\RagCore\Ocr\OcrFactory;
use Lzhx00\RagCore\Rag\VerifiedAnswers;
use Lzhx00\RagCore\VectorDb\QdrantClient;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;

class RagCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/rag.php', 'rag');

        $this->app->singleton(LLMClient::class);

        $this->app->singleton(VectorDbInterface::class, QdrantClient::class);

        $this->app->singleton(OcrEngine::class, fn() => OcrFactory::make(config('rag.ocr_driver')));

        // Registered explicitly: the services take it as an optional constructor argument, and the
        // container passes the default (null) for an optional class that has no binding.
        $this->app->singleton(VerifiedAnswers::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([RagInstall::class, RagIngest::class, RagQuery::class, RagList::class, RagRemove::class, RagFeedbackCommand::class, RagEval::class]);

            $this->publishes([__DIR__ . '/../config/rag.php' => config_path('rag.php')], 'rag-config');
            $this->publishes([__DIR__ . '/../database/migrations' => database_path('migrations')], 'rag-migrations');
        }
    }
}
