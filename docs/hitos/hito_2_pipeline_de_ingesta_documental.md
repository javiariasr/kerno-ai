# Hito 2: Pipeline de Ingesta Documental (Adaptador Cloud para Dogfooding)

## 1. Objetivo del Hito

Permitir que el sistema lea, limpie, estructure y vectorice documentos reales de la empresa (PDFs, Word y Excel) desde Google Drive o SharePoint, etiquetando cada fragmento con su departamento propietario para su posterior búsqueda segura.

## 2. Alcance y Entregables por Puntos

### Punto 2.1: Puerto de Origen Documental y Mapeo de Carpetas (`DocumentIngestion\Domain`)

* **Entidades y Contratos:**
  * `DocumentSourceInterface`: Interfaz que define operaciones agnósticas al proveedor (`listModifiedFiles()`, `downloadFileStream()`, `getFileMetadata()`).
  * `FolderDepartmentMapping`: Entidad que vincula el identificador de una carpeta raíz externa (ej. carpeta *"02_Comercial"* en Drive/SharePoint) con un `DepartmentId` interno del sistema.
  * `IngestedDocument`: Registro de control de cada archivo procesado (`document_id`, `external_id`, `file_name`, `mime_type`, `content_hash_sha256`, `department_id`, `last_indexed_at`, `status`).

### Punto 2.2: Adaptador Inicial (Google Drive / Microsoft Graph SharePoint)

* **Implementación en `Infrastructure`:**
  * Desarrollar el adaptador concreto para el almacenamiento elegido para las pruebas internas (Google Drive API mediante Cuenta de Servicio o Microsoft Graph API para SharePoint).
  * Soportar recorrido recursivo de subcarpetas heredando el `DepartmentId` configurado en la carpeta raíz mapeada.
  * Cifrar las credenciales/tokens de acceso a la API en base de datos mediante el componente de cifrado de Symfony.

### Punto 2.3: Procesamiento Asíncrono e Idempotente (Symfony Messenger)

* **Flujo de sincronización:**
  * Comando y tarea programada (`Symfony Scheduler`) que escanea periódicamente las carpetas vinculadas.
  * **Detección de cambios por Hash:** Si el `content_hash_sha256` del archivo no ha cambiado respecto a `IngestedDocument`, el archivo se omite para ahorrar recursos. Si ha cambiado, se borran sus vectores antiguos y se reindexa. Si el archivo fue eliminado en origen, se marca como borrado y se eliminan sus vectores.
  * Despacho de mensajes `ProcessDocumentMessage` a la cola asíncrona de Messenger.

### Punto 2.4: Extracción Estructurada, Chunking y Vectorización

* **Extracción vía Docling:**
  * Enviar el binario al contenedor `document_parser` (Docling) para obtener **Markdown estructurado**, preservando encabezados, listas y tablas de tarifas/presupuestos en Excel y PDF.
  * Activar OCR automático únicamente cuando Docling detecte un PDF sin capa de texto seleccionable.
* **Troceado (*Chunking*) y *Embeddings*:**
  * Dividir el Markdown respetando la estructura de secciones y tablas (tamaño objetivo: 500-800 tokens con solapamiento del 10-15%).
  * Solicitar los vectores a Ollama (`nomic-embed-text` o `bge-m3`) y persistir en PostgreSQL (`pgvector`) la tabla `document_chunks` con: `chunk_id`, `document_id`, `department_id` (indexado), `content`, `tsv_content` (para búsqueda por palabras clave), `embedding` y `metadata` (nombre de archivo, número de página, sección).

## 3. Criterios de Aceptación (Definition of Done)

1. Un administrador vincula una carpeta real de Drive/SharePoint con al menos 50 archivos variados (PDF, `.docx`, `.xlsx`) a un departamento desde la interfaz web.
2. El *worker* de Messenger procesa la cola en segundo plano sin bloquear la web y rellena la tabla `document_chunks` con vectores válidos y `department_id` asignado.
3. Si se ejecuta una segunda sincronización sin modificar archivos, el sistema procesa 0 documentos (idempotencia verificada).
4. Si se modifica un Excel de precios en origen, la siguiente sincronización actualiza sus fragmentos en `pgvector`.