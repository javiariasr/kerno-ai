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
     *
     * Si se activa la señal, la implementación corta la petición al modelo,
     * para que deje de ocupar recursos, y termina sin excepción.
     *
     * @param non-empty-list<PromptMessage> $messages
     *
     * @return iterable<string>
     *
     * @throws ChatModelUnavailable también a mitad, cuando ya hay texto entregado
     */
    public function stream(array $messages, AbortSignal $signal): iterable;

    public function model(): string;
}
