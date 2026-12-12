<?php

declare(strict_types=1);

namespace App\Tests\External\KnowledgeRetrieval;

use App\DocumentIngestion\Infrastructure\Ollama\OllamaEmbeddingGenerator;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Infrastructure\Ollama\OllamaQueryEmbedder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Mide el umbral de RelevancePolicy con nomic-embed-text real: preguntas con y
 * sin respuesta en un corpus de empresa inventado. Escribe la tabla completa
 * en la salida de errores. Hay que repetirlo si cambia el modelo de
 * embeddings, sus prefijos o el umbral. Excluido por defecto:
 *
 *     docker compose exec app bin/phpunit --group external --filter RelevanceCalibrationTest
 */
#[Group('external')]
final class RelevanceCalibrationTest extends TestCase
{
    private const array CORPUS = [
        'Plan Básico de mantenimiento: 310 euros al mes, con dos visitas al año. Plan Avanzado de mantenimiento: 520 euros al mes, con cuatro visitas y piezas incluidas.',
        'El contrato de mantenimiento tiene una permanencia de 12 meses y se renueva automáticamente. Para darse de baja hay que avisar por escrito con 30 días de antelación.',
        'El técnico revisa la caldera cada seis meses, limpia el quemador, mide la combustión y entrega un informe firmado al cliente.',
        'Las facturas se pagan por transferencia a 30 días desde su fecha. Los impagos de más de 60 días suspenden el servicio.',
        'Cada empleado dispone de 23 días laborables de vacaciones al año. Se solicitan al responsable con al menos 15 días de antelación.',
        'Los gastos de viaje se justifican con su recibo en los cinco días siguientes. La dieta máxima es de 45 euros diarios.',
        'En caso de fuga de gas, cierre la llave general, ventile el local, no accione interruptores y llame al servicio de urgencias 24 horas.',
        'Los datos personales de los clientes se conservan cinco años después de terminar el contrato y solo accede a ellos el departamento de administración.',
        'La bomba de circulación AX-200B tiene un caudal máximo de 3,2 metros cúbicos por hora y una garantía del fabricante de dos años.',
        'Las copias de seguridad del servidor se hacen cada noche y se guardan 30 días en un centro de datos externo.',
    ];

    private const array ANSWERABLE = [
        '¿Cuánto cuesta el plan Avanzado de mantenimiento?',
        '¿Qué permanencia tiene el contrato de mantenimiento?',
        '¿Cada cuánto se revisa la caldera?',
        '¿En qué plazo se pagan las facturas?',
        '¿Cuántos días de vacaciones tengo al año?',
        '¿Cuál es la dieta máxima en un viaje?',
        '¿Qué hago si hay una fuga de gas?',
        '¿Cuánto tiempo se conservan los datos de los clientes?',
        '¿Qué garantía tiene la bomba de circulación?',
        '¿Cuánto tiempo se guardan las copias de seguridad?',
        // Dicho de otra manera.
        'precio mensual de la tarifa superior',
        '¿Cómo puedo cancelar el servicio?',
        '¿Qué comprueba el operario en su visita?',
        '¿Qué pasa si un cliente no paga?',
        '¿Con cuánta antelación pido mis días libres?',
        '¿Me devuelven lo que gasto en un desplazamiento?',
        'huele a gas en la cocina',
        '¿Quién puede ver la información personal de los clientes?',
        '¿Qué caudal da la bomba?',
        '¿Podemos recuperar un archivo borrado la semana pasada?',
        // Sin tildes ni signos.
        'cuantos dias de vacaciones tengo al ano',
        'cada cuanto se revisa la caldera',
        'cuanto cuesta el plan basico',
    ];

    private const array UNRELATED = [
        '¿Cuál es la receta de la paella valenciana?',
        '¿Quién ganó el mundial de fútbol de 2010?',
        '¿Qué temperatura hace en Marte?',
        '¿Cuál es la capital de Australia?',
        '¿Quién pintó Las meninas?',
        '¿Cuántos habitantes tiene Japón?',
        '¿Cómo se juega al ajedrez?',
        '¿Qué es un agujero negro?',
        '¿Cómo se crea una ventana con Java Swing?',
        '¿Cuál es la mejor serie de este año?',
        'Cuéntame un chiste',
        'hola',
        'gracias',
        // Cercanas al negocio, pero sin respuesta en el corpus.
        '¿Quién es el director general?',
        '¿Cuál es la contraseña de la wifi?',
        '¿Cuándo es la cena de empresa?',
        '¿Cuántas plazas de garaje tiene la oficina?',
    ];

    public function testTheDefaultThresholdAcceptsDirectQuestionsAndRejectsUnrelatedOnes(): void
    {
        $documents = new OllamaEmbeddingGenerator(HttpClient::createForBaseUri(self::baseUrl()), 'nomic-embed-text', 768, 16, 120);
        $vectors = array_column($documents->embedDocuments(self::CORPUS), 'values');

        $answerable = self::scores(self::ANSWERABLE, $vectors);
        $unrelated = self::scores(self::UNRELATED, $vectors);
        self::report($answerable, $unrelated);

        // Las dos poblaciones se solapan: ningún valor acierta siempre. Las
        // preguntas dichas con las palabras del documento pasan; algunas
        // paráfrasis no. De las ajenas, se admite una.
        $threshold = RelevancePolicy::DEFAULT_THRESHOLD;
        foreach (\array_slice(self::ANSWERABLE, 0, 10) as $direct) {
            self::assertGreaterThanOrEqual($threshold, $answerable[$direct], $direct);
        }
        self::assertLessThanOrEqual(7, self::below($answerable, $threshold));
        self::assertLessThanOrEqual(1, \count($unrelated) - self::below($unrelated, $threshold));
    }

    /**
     * @param list<string>       $questions
     * @param list<list<float>>  $vectors
     *
     * @return array<string, float> pregunta => similitud con el fragmento más parecido
     */
    private static function scores(array $questions, array $vectors): array
    {
        $embedder = new OllamaQueryEmbedder(HttpClient::createForBaseUri(self::baseUrl()), 'nomic-embed-text', 768, 60);
        $scores = [];
        foreach ($questions as $question) {
            $query = $embedder->embedQuery($question)->values;
            $best = -1.0;
            foreach ($vectors as $vector) {
                $best = max($best, self::cosine($query, $vector));
            }
            $scores[$question] = $best;
        }
        asort($scores);

        return $scores;
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function cosine(array $a, array $b): float
    {
        $dot = $normA = $normB = 0.0;
        foreach ($a as $i => $value) {
            $dot += $value * $b[$i];
            $normA += $value ** 2;
            $normB += $b[$i] ** 2;
        }

        return $dot / sqrt($normA * $normB);
    }

    /**
     * @param array<string, float> $scores
     */
    private static function below(array $scores, float $threshold): int
    {
        return \count(array_filter($scores, static fn (float $score): bool => $score < $threshold));
    }

    /**
     * @param array<string, float> $answerable
     * @param array<string, float> $unrelated
     */
    private static function report(array $answerable, array $unrelated): void
    {
        $lines = [];
        foreach (['Con respuesta' => $answerable, 'Sin respuesta' => $unrelated] as $title => $scores) {
            $lines[] = "\n".$title;
            foreach ($scores as $question => $score) {
                $lines[] = \sprintf('  %.3f  %s', $score, $question);
            }
        }
        $lines[] = "\nUmbral  rechaza con respuesta  acepta sin respuesta";
        foreach ([0.62, 0.64, 0.65, 0.66, 0.67, 0.68, 0.69, 0.70, 0.72] as $threshold) {
            $lines[] = \sprintf(
                '%.2f    %2d de %d               %2d de %d',
                $threshold,
                self::below($answerable, $threshold),
                \count($answerable),
                \count($unrelated) - self::below($unrelated, $threshold),
                \count($unrelated),
            );
        }
        fwrite(\STDERR, implode("\n", $lines)."\n");
    }

    /**
     * La fija Compose en el contenedor.
     */
    private static function baseUrl(): string
    {
        $url = $_SERVER['OLLAMA_BASE_URL'] ?? null;
        self::assertIsString($url);

        return $url;
    }
}
