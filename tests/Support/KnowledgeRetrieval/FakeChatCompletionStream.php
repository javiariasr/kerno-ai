<?php

declare(strict_types=1);

namespace App\Tests\Support\KnowledgeRetrieval;

use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\ChatCompletionStream;
use App\KnowledgeRetrieval\Domain\Completion\CompletionMetrics;
use App\KnowledgeRetrieval\Domain\Completion\PromptMessage;

/**
 * Responde lo que se le prepare con willAnswer(). Una excepción en la lista
 * simula que el modelo falla en ese punto.
 */
final class FakeChatCompletionStream implements ChatCompletionStream
{
    /** @var list<non-empty-list<PromptMessage>> */
    public array $prompts = [];

    /** @var (\Closure(): void)|null se llama al empezar a generar */
    public ?\Closure $onStream = null;

    /** @var list<string|\Throwable> */
    private array $pieces = [];
    private bool $isTruncated = false;

    public function willAnswer(string|\Throwable ...$pieces): void
    {
        $this->pieces = array_values($pieces);
    }

    public function willBeTruncated(): void
    {
        $this->isTruncated = true;
    }

    public function model(): string
    {
        return 'modelo-de-prueba';
    }

    public function stream(array $messages, AbortSignal $signal): \Generator
    {
        $this->prompts[] = $messages;
        ($this->onStream ?? static fn () => null)();
        foreach ($this->pieces as $piece) {
            if ($piece instanceof \Throwable) {
                throw $piece;
            }
            yield $piece;
            if ($signal->isAborted()) {
                return null;
            }
        }

        return new CompletionMetrics(321, 45, 678, $this->isTruncated);
    }

    public function lastPrompt(): string
    {
        return implode("\n", array_column($this->prompts[array_key_last($this->prompts) ?? throw new \LogicException('No se ha llamado al modelo.')], 'content'));
    }
}
