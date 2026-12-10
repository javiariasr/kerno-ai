# Hito 3: Motor RAG Seguro y Chat con Citas Exactas (Streaming SSE)

## 1. Objetivo del Hito

Ofrecer a los empleados una interfaz conversacional rápida y fiable que responda preguntas sobre la documentación de su empresa en tiempo real, garantizando aislamiento estricto entre departamentos y trazabilidad verificable hacia el documento fuente.

## 2. Alcance y Entregables por Puntos

### Punto 3.1: Recuperación Híbrida con Pre-filtrado de Seguridad (`KnowledgeRetrieval`)

* **Contrato obligatorio:**
  * `VectorStoreInterface::search(string $query, SecurityContext $context, int $limit = 6): array`
* **Consulta Híbrida en PostgreSQL:**
  * **Pre-filtrado obligatorio:** La consulta SQL aplica siempre `WHERE department_id = ANY(:allowed_department_ids)` **antes** de ejecutar cualquier cálculo de similitud. Un fragmento de otro departamento jamás entra en memoria de aplicación.
  * **Fusión Híbrida (RRF - Reciprocal Rank Fusion):** Combinar búsqueda semántica por distancia coseno en `pgvector` con búsqueda léxica exacta mediante `ts_rank` (`tsvector` de PostgreSQL en español), asegurando precisión tanto en preguntas conceptuales como en búsqueda de códigos, CIFs o referencias exactas.

### Punto 3.2: Orquestación del Prompt y Control Anti-Alucinaciones

* **Construcción del Prompt de Sistema:**
  * Instruir al modelo local (Ollama) para que responda exclusivamente basándose en los fragmentos entregados en el contexto.
  * Exigir citas en línea con formato estándar (ej. `[Fuente: Tarifa_2026.xlsx, Hoja 1]`).
  * Obligar al modelo a responder *"No dispongo de información autorizada en la documentación accesible para responder a esta consulta"* cuando el contexto recuperado sea insuficiente o irrelevante.

### Punto 3.3: Interfaz de Chat con Streaming en Tiempo Real (SSE)

* **Backend en FrankenPHP:**
  * Endpoint `POST /api/chat/stream` que devuelve `StreamedResponse` (`text/event-stream`) retransmitiendo token a token la salida de Ollama sin esperar a que finalice la generación completa.
* **Frontend en Symfony UX:**
  * Interfaz de chat limpia con historial de conversaciones por usuario, renderizado de Markdown/tablas en vivo y tarjetas laterales desplegables con los fragmentos originales citados y enlace al archivo fuente.

### Punto 3.4: Auditoría de Consultas

* Registrar en `AuditCompliance` cada consulta realizada: usuario, fecha, pregunta formulada (o hash si se configura privacidad estricta), IDs de documentos recuperados y tiempo de respuesta.

## 3. Criterios de Aceptación (Definition of Done)

1. Dos usuarios de departamentos distintos realizan exactamente la misma pregunta sobre un dato confidencial ubicado en una carpeta restringida: el usuario autorizado recibe la respuesta con su cita exacta; el no autorizado recibe el mensaje de falta de información autorizada.
2. El primer token de respuesta aparece en pantalla en menos de 3 segundos desde el envío de la pregunta.
3. Las consultas que incluyen códigos numéricos o nombres propios exactos recuperan el documento correcto gracias a la búsqueda híbrida.