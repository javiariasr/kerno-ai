<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion;

use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;

interface ChatCompletionStream
{
    /**
     * Respuesta del modelo en trozos, según se generan. Un trozo vacío indica
     * que el modelo sigue trabajando sin texto nuevo: da ocasión a comprobar
     * si el usuario sigue conectado mientras se procesa un prompt largo.
     * Llega al menos uno por segundo.
     *
     * Si se activa la señal, o si quien consume deja de iterar, la
     * implementación corta la petición para que el modelo no siga generando.
     *
     * El valor de retorno del generador son las métricas; null si se abortó.
     *
     * @param non-empty-list<PromptMessage> $messages
     *
     * @return \Generator<int, string, void, CompletionMetrics|null>
     *
     * @throws ChatModelUnavailable también a mitad, cuando ya hay texto entregado
     */
    public function stream(array $messages, AbortSignal $signal): \Generator;

    public function model(): string;
}
