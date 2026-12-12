<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'DocumentIngestion (Hito 3): búsqueda de texto sin acentos y con el nombre del archivo, y vista pública searchable_chunks.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS unaccent');

        // Las palabras vacías se quitan antes que los acentos: la lista de
        // PostgreSQL lleva tildes («más», «también»).
        $this->addSql('CREATE TEXT SEARCH DICTIONARY public.kerno_es_stop (TEMPLATE = pg_catalog.simple, STOPWORDS = spanish, ACCEPT = false)');
        $this->addSql('CREATE TEXT SEARCH CONFIGURATION public.kerno_es (COPY = pg_catalog.spanish)');
        $this->addSql('ALTER TEXT SEARCH CONFIGURATION public.kerno_es ALTER MAPPING FOR asciiword, asciihword, hword_asciipart, word, hword, hword_part WITH public.kerno_es_stop, public.unaccent, pg_catalog.spanish_stem');

        // Se indexan las dos formas de cada palabra. kerno_es iguala «García»
        // y «Garcia», pero el lematizador necesita la tilde para reconocer
        // «-ción»: sin ella, «instalación» e «instalaciones» no coinciden.
        // La configuración spanish sí las une. NFC porque los nombres de
        // archivo de macOS llegan con las tildes descompuestas.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION public.kerno_search_vector(input text) RETURNS tsvector
            LANGUAGE sql IMMUTABLE PARALLEL SAFE
            RETURN to_tsvector('public.kerno_es', normalize(input, NFC)) || to_tsvector('pg_catalog.spanish', normalize(input, NFC))
            SQL);
        // Consulta para ese índice. Basta con que aparezca un término: con
        // AND, una pregunta en lenguaje natural casi nunca coincide con nada.
        // Los códigos con guiones o barras siguen siendo una frase (<->).
        // Las palabras interrogativas se quitan antes: PostgreSQL no tiene
        // por vacías las formas con tilde, y «cómo» coincidiría con cualquier
        // sección titulada «¿Cómo…?».
        $this->addSql(<<<'SQL'
            CREATE FUNCTION public.kerno_search_query(input text) RETURNS tsquery
            LANGUAGE sql IMMUTABLE PARALLEL SAFE
            BEGIN ATOMIC
                SELECT replace(plainto_tsquery('public.kerno_es', q.question)::text, ' & ', ' | ')::tsquery
                    || replace(plainto_tsquery('pg_catalog.spanish', q.question)::text, ' & ', ' | ')::tsquery
                FROM (SELECT regexp_replace(
                    normalize(input, NFC),
                    '\m(c[oó]mo|cu[aá]l(es)?|cu[aá]ndo|cu[aá]nt[oa]s?|a?d[oó]nde|qu[eé]|qui[eé]n(es)?)\M', ' ', 'gi'
                ) AS question) q;
            END
            SQL);

        // Reescribe la tabla y reconstruye sus índices, el GIN incluido; no
        // hay que recalcular embeddings. Pesos: sección A, contenido B y
        // nombre del archivo C. El nombre va sin extensión (con ella,
        // «Tarifa_2026.xlsx» es una sola palabra) y en dos versiones: tal
        // cual, para los códigos con guiones, y con los separadores como
        // espacios.
        $this->addSql(<<<'SQL'
            ALTER TABLE document_chunks ALTER COLUMN content_tsv SET EXPRESSION AS (
                setweight(public.kerno_search_vector(coalesce(section_path, '')), 'A')
                || setweight(public.kerno_search_vector(content), 'B')
                || setweight(public.kerno_search_vector(regexp_replace(coalesce(metadata->>'file_name', ''), '\.[[:alnum:]]{1,5}$', '')), 'C')
                || setweight(public.kerno_search_vector(translate(regexp_replace(coalesce(metadata->>'file_name', ''), '\.[[:alnum:]]{1,5}$', ''), '_-.', '   ')), 'C')
            )
            SQL);

        // Generación de la que sale cada fragmento. documents.generation ya es
        // la siguiente desde que se pide un reproceso, mientras los fragmentos
        // siguen siendo los anteriores: una cita de ese momento apuntaría a
        // una versión equivocada. Para los existentes se deduce del estado.
        $this->addSql('ALTER TABLE document_chunks ADD document_generation INT DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE document_chunks c
            SET document_generation = CASE WHEN d.status = 'indexed' THEN d.generation ELSE GREATEST(d.generation - 1, 1) END
            FROM documents d WHERE d.id = c.document_id
            SQL);
        $this->addSql('ALTER TABLE document_chunks ALTER document_generation SET NOT NULL, ALTER document_generation DROP DEFAULT, ADD CONSTRAINT chk_document_chunks_generation CHECK (document_generation >= 1)');

        // Contrato público de DocumentIngestion para otros módulos, que no
        // leen sus tablas. SearchableChunksViewTest fija sus columnas.
        // No filtra por departamento: es obligación de quien consulta.
        $this->addSql(<<<'SQL'
            CREATE VIEW searchable_chunks AS
            SELECT
                c.id AS chunk_id,
                c.document_id,
                c.department_id,
                c.document_generation,
                c.chunk_index,
                d.original_filename AS document_title,
                d.format AS document_format,
                d.source AS source_type,
                d.external_id,
                c.page_start,
                c.page_end,
                c.section_path,
                c.content,
                encode(sha256(convert_to(c.content, 'UTF8')), 'hex') AS content_hash,
                c.embedding,
                d.embedding_model,
                c.content_tsv,
                d.status = 'failed' AS last_reprocess_failed
            FROM document_chunks c
            JOIN documents d ON d.id = c.document_id
            WHERE d.status <> 'deleted' AND d.last_indexed_at IS NOT NULL
            SQL);
        $this->addSql("COMMENT ON VIEW searchable_chunks IS 'Contrato público de DocumentIngestion: fragmentos buscables, también durante un reproceso. Filtrar siempre por department_id.'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW searchable_chunks');
        $this->addSql('ALTER TABLE document_chunks DROP CONSTRAINT chk_document_chunks_generation, DROP COLUMN document_generation');
        $this->addSql(<<<'SQL'
            ALTER TABLE document_chunks ALTER COLUMN content_tsv SET EXPRESSION AS (
                setweight(to_tsvector('spanish', coalesce(section_path, '')), 'A')
                || setweight(to_tsvector('spanish', content), 'B')
            )
            SQL);
        $this->addSql('DROP FUNCTION public.kerno_search_query(text)');
        $this->addSql('DROP FUNCTION public.kerno_search_vector(text)');
        $this->addSql('DROP TEXT SEARCH CONFIGURATION public.kerno_es');
        $this->addSql('DROP TEXT SEARCH DICTIONARY public.kerno_es_stop');
        // La extensión unaccent se queda, como vector en Version20261211120000.
    }
}
