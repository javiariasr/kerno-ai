<?php

declare(strict_types=1);

namespace App\Tests\Functional\KnowledgeRetrieval;

use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\Tests\Functional\DocumentIngestion\DocumentWebTestCase;

/**
 * Los documentos de DocumentWebTestCase con un texto conocido y el vector de
 * FakeQueryEmbedder: cualquier pregunta encuentra los del usuario. Ana y
 * Carlos están en COM; Marta y el administrador, en DIR.
 */
abstract class ChatWebTestCase extends DocumentWebTestCase
{
    use ChatRequests;

    protected const string COM_TEXT = 'El plan Avanzado de mantenimiento cuesta 520 euros al mes.';
    protected const string DIR_TEXT = 'Dirección prevé abrir una sede en Lugo.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setChunk(self::COM_DOCUMENT, self::COM_TEXT);
        $this->setChunk(self::DIR_DOCUMENT, self::DIR_TEXT);
        $this->model()->willAnswer('Cuesta 520 euros', ' al mes [1].');
    }

    /**
     * Deja un solo fragmento en el documento, con este texto.
     */
    protected function setChunk(string $documentId, string $text): void
    {
        $this->connection()->executeStatement('DELETE FROM document_chunks WHERE document_id = ? AND chunk_index > 0', [$documentId]);
        self::assertSame(1, $this->connection()->executeStatement(
            'UPDATE document_chunks SET content = ?, embedding = ? WHERE document_id = ?',
            [$text, '['.implode(',', [1, ...array_fill(0, 767, 0)]).']', $documentId],
        ));
        $this->connection()->executeStatement("UPDATE documents SET embedding_model = 'nomic-embed-text' WHERE id = ?", [$documentId]);
    }

    protected function addAnaToDir(): void
    {
        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::COM, self::DIR]));
    }
}
