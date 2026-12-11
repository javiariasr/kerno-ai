# Kerno AI

Kerno AI es un asistente de conocimiento para pymes que se instala en la propia empresa. Lee la documentación interna (PDF, Word, Excel, PowerPoint), la indexa y permite a los empleados hacer preguntas sobre ella en lenguaje natural, con respuestas que citan el documento y la página de origen. Más adelante también redactará presupuestos y propuestas comerciales a partir de ese conocimiento.

Dos principios guían el diseño:

- **Todo se ejecuta en local.** Los modelos de lenguaje (Ollama) y la extracción de documentos (Docling) corren en contenedores propios. Ningún documento sale de la empresa.
- **Cada empleado solo ve lo de sus departamentos.** Un comercial no puede obtener, ni siquiera a través de la IA, información de un departamento al que no pertenece. Esta regla se aplica en la base de datos, no en la interfaz.

El proyecto avanza por hitos, descritos en [docs/hitos/](docs/hitos/). Este documento explica la arquitectura y lo hecho en los hitos 0, 1 y 2A.

## Índice

- [Stack tecnológico](#stack-tecnológico)
- [Arquitectura](#arquitectura)
- [Puesta en marcha](#puesta-en-marcha)
- [Hito 0: cimientos y guardarraíles](#hito-0-cimientos-y-guardarraíles)
- [Hito 1: identidad, departamentos y auditoría](#hito-1-identidad-departamentos-y-auditoría)
- [Hito 2A: ingesta documental, extracción y chunking semántico](#hito-2a-ingesta-documental-extracción-y-chunking-semántico)
- [Calidad y tests](#calidad-y-tests)
- [Hoja de ruta](#hoja-de-ruta)

## Stack tecnológico

| Pieza | Tecnología | Para qué |
|---|---|---|
| Lenguaje y framework | PHP 8.4, Symfony 8.2 | Toda la aplicación |
| Servidor web | FrankenPHP en modo worker | Mantiene Symfony en memoria entre peticiones; preparado para respuestas en streaming (SSE) |
| Base de datos | PostgreSQL 17 con `pgvector` | Datos de negocio y, desde el Hito 2A, los fragmentos de los documentos con su vector y su índice de texto |
| IA local | Ollama | Modelos de lenguaje y embeddings (`nomic-embed-text`, 768 dimensiones) |
| Extracción documental | Docling (`docling-serve`) | Convierte PDF, DOCX, XLSX y PPTX en texto estructurado, con OCR para los PDF escaneados |
| Interfaz | Twig, Symfony UX (Turbo, Stimulus, Live Components) | Pantallas reactivas sin un frontend aparte |
| Mensajería | Symfony Messenger | Buses de comandos, consultas y eventos; cola asíncrona `async_ingestion` para procesar documentos |
| Calidad | PHPStan nivel 8, Deptrac, PHPUnit | Tipado estricto, fronteras de arquitectura y tests |

Las imágenes de PostgreSQL, Ollama y Docling se fijan por etiqueta y digest en [compose.override.yaml](compose.override.yaml) (pgvector `1.0.0-pg17`, Ollama `0.40.21`, docling-serve `v1.42.0`), para que lo que se prueba sea lo que se ejecuta.

## Arquitectura

### Monolito modular

La aplicación es un solo despliegue, pero el código está dividido en **módulos** (contextos delimitados) independientes, cada uno con su propio modelo y responsabilidades. Así se mantiene la sencillez operativa de un monolito sin que el código se convierta en una sola pieza acoplada.

| Módulo | Responsabilidad | Estado |
|---|---|---|
| `src/IdentityAccess` | Usuarios, roles, departamentos y contexto de seguridad | Hito 1 |
| `src/AuditCompliance` | Registro inmutable de acciones | Hito 1 |
| `src/DocumentIngestion` | Lectura de fuentes (Drive, SharePoint, SMB), extracción y troceado | Hito 2A (subida manual); fuentes externas en el 2B |
| `src/KnowledgeRetrieval` | Búsqueda híbrida vectorial y de texto, RAG y chat | Hito 3 |
| `src/ProposalGenerator` | Presupuestos y propuestas | Hito 4 |
| `src/Shared` | Solo primitivas genéricas: identificadores, reloj, interfaces de los buses, health checks | Transversal |

### Arquitectura hexagonal dentro de cada módulo

Cada módulo tiene exactamente tres capas:

```mermaid
flowchart LR
    I["Infrastructure<br/>controladores, Doctrine,<br/>clientes HTTP, consola"] --> A["Application<br/>casos de uso:<br/>commands, queries, handlers"]
    A --> D["Domain<br/>entidades, value objects,<br/>puertos (interfaces)"]
    I --> D
```

- **Domain**: el modelo de negocio en PHP puro, sin importar nada de Symfony ni de Doctrine. Define *puertos*: interfaces como `UserRepository` que el dominio necesita y que no sabe cómo se implementan.
- **Application**: los casos de uso (por ejemplo `RegisterUser` o `ReassignUserDepartments`), ejecutados como comandos y consultas a través de Symfony Messenger. Solo depende del dominio.
- **Infrastructure**: los *adaptadores*, el código que habla con el mundo exterior: controladores HTTP, repositorios Doctrine, consultas SQL, comandos de consola y plantillas.

Las dependencias solo apuntan hacia dentro. Esto permite, por ejemplo, cambiar el origen de los usuarios (hoy locales, en el futuro LDAP u OIDC) implementando de nuevo el puerto `IdentityProviderInterface` sin tocar el dominio.

La persistencia del dominio se mapea en XML dentro de `Infrastructure/Persistence/Doctrine/Mapping`, para que las entidades no lleven atributos de Doctrine.

### Comunicación entre módulos

Un módulo nunca importa el `Domain` ni la `Infrastructure` de otro. Solo puede usar la capa `Application` de los módulos permitidos (sus comandos, consultas, vistas y eventos públicos):

```
DocumentIngestion, KnowledgeRetrieval  →  IdentityAccess
AuditCompliance                        →  IdentityAccess, DocumentIngestion
ProposalGenerator                      →  IdentityAccess, KnowledgeRetrieval
```

Por ejemplo, `AuditCompliance` no consulta las tablas de usuarios ni de documentos: escucha los eventos que publican `IdentityAccess` (`UserRegistered`, `UserDepartmentsReassigned`…) y `DocumentIngestion` (`DocumentUploaded`, `DocumentIndexed`…) y los registra.

### Buses de mensajes

Toda operación pasa por uno de los buses de Symfony Messenger. Los tres primeros se usan a través de interfaces propias de `Shared`:

| Bus | Interfaz | Uso |
|---|---|---|
| `command.bus` | `CommandBus` | Operaciones que cambian el estado. Cada comando se ejecuta dentro de una transacción de base de datos |
| `query.bus` | `QueryBus` | Lecturas. Devuelven vistas (DTO `readonly`), nunca entidades |
| `event.bus` | `EventBus` | Eventos de integración entre módulos |
| `ingestion.bus` | `DocumentProcessingQueue` | Procesamiento asíncrono de documentos (Hito 2A). Sin transacción global: Docling y Ollama pueden tardar minutos, así que el handler abre transacciones cortas |

### Regla de seguridad: aislamiento por departamento

Es la regla más importante del proyecto (sección 4 de [AGENTS.md](AGENTS.md)):

1. Toda lectura de datos de negocio recibe un `SecurityContext` inmutable con los departamentos autorizados del usuario.
2. El filtro por departamento se aplica **en la consulta SQL**, antes de cualquier cálculo de similitud vectorial. Nunca se recuperan datos para filtrarlos después en PHP.
3. El rol de administrador **no** concede acceso automático a todos los departamentos: un administrador gestiona la organización, pero solo ve documentos de los departamentos a los que pertenece de forma explícita.

### Guardarraíles automáticos

Las reglas anteriores no dependen de la disciplina de quien escribe el código:

- **Deptrac** ([deptrac.yaml](deptrac.yaml)) define una capa por módulo y rol (18 en total) y falla si alguien, por ejemplo, importa Doctrine en un `Domain` o usa la `Infrastructure` de otro módulo.
- **PHPStan** en nivel 8 analiza `src/` y `tests/`.
- **[AGENTS.md](AGENTS.md)** recoge las reglas de arquitectura y estilo para cualquier desarrollador o asistente de código que trabaje en el proyecto.

## Puesta en marcha

Requisitos: Docker con Docker Compose. PHP no hace falta en el equipo: todos los comandos se ejecutan dentro del contenedor `app`.

```bash
# 1. Levantar los servicios (app, worker, db, ollama, docling)
docker compose up -d --build

# 2. Instalar dependencias
docker compose exec app composer install

# 3. Secreto local: .env solo trae un valor de relleno
echo "APP_SECRET=$(openssl rand -hex 16)" > .env.local

# 4. Crear el esquema de la base de datos
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction

# 5. Crear el administrador inicial (pide los datos que falten; la contraseña, sin mostrarla)
docker compose exec app php bin/console kerno:identity:create-admin

# 6. Descargar el modelo de embeddings que usa la ingesta
docker compose exec ollama ollama pull nomic-embed-text
```

Después:

- `http://localhost:8080/login`: inicio de sesión.
- `http://localhost:8080/admin`: administración de usuarios y departamentos (solo `ROLE_ADMIN`).
- `http://localhost:8080/cuenta`: contexto de seguridad del usuario conectado.
- `http://localhost:8080/documents`: documentos de los departamentos del usuario.
- `http://localhost:8080/health`: estado de PostgreSQL, Ollama y Docling en JSON.

En desarrollo, el worker de FrankenPHP se reinicia solo al cambiar `src/`, `config/`, `.env*` o `composer.lock` (ver [compose.override.yaml](compose.override.yaml)). El contenedor `worker`, que procesa los documentos, no recarga el código: tras cambiar `src/` o `config/` hay que ejecutar `docker compose restart worker`.

### Variables de entorno

`.env` está versionado y solo contiene valores por defecto no sensibles. Los secretos van en `.env.local`, que no se versiona. `APP_SECRET` no se define en `.env.dev`, porque Symfony carga ese archivo después de `.env.local` y taparía el valor real.

## Hito 0: cimientos y guardarraíles

Objetivo: un entorno reproducible y unas reglas de arquitectura que se comprueban solas desde el primer día. Especificación: [docs/hitos/especificacion_funcional_y_tecnica_hito_0.md](docs/hitos/especificacion_funcional_y_tecnica_hito_0.md).

**Qué se hizo:**

- **Infraestructura en Docker Compose** ([compose.yaml](compose.yaml)) con cuatro servicios en una red propia (`kerno-net`):
  - `app`: FrankenPHP con PHP 8.4. El [Dockerfile](Dockerfile) añade `pdo_pgsql`, `intl`, `zip`, `opcache`, `apcu` y Composer.
  - `db`: PostgreSQL 17 con `pgvector` y volumen persistente.
  - `ollama`: motor de modelos con volumen persistente para no volver a descargarlos.
  - `docling`: servicio de extracción de documentos.
- **Proyecto Symfony 8.2** con Symfony UX (Turbo y Stimulus), Messenger con transporte Doctrine y FrankenPHP en modo worker.
- **Estructura de monolito modular**: los seis módulos de `src/`, cada uno con sus carpetas `Domain`, `Application` e `Infrastructure`.
- **Guardarraíles**: Deptrac con las fronteras entre capas y módulos, PHPStan en nivel 8 y el archivo de reglas `AGENTS.md`.
- **Endpoint `GET /health`** en `Shared`. Ejecuta todas las comprobaciones registradas (`HealthCheckInterface`) y responde 200 si todo está bien o 503 si algo falla:
  - PostgreSQL: conexión, versión y extensión `vector`, que crea si no existe.
  - Ollama: conexión y número de modelos descargados.
  - Docling: conexión y versiones de `docling-serve` y `docling` (añadida en el Hito 2A).

**Partes de la especificación aún sin implementar:**

- Comprobación del estado de los workers de Messenger en `/health`.
- Comando `app:system:init` (migraciones, extensión `vector` y descarga de modelos base).
- Formateador de código (PHP-CS-Fixer o Pint) y plantilla `.env.example`.
- En `compose.yaml`, la base de datos, Ollama y Docling publican sus puertos en el host para facilitar el desarrollo. La especificación pide que solo `app` sea accesible desde fuera.

## Hito 1: identidad, departamentos y auditoría

Objetivo: construir el control de acceso **antes** de ingestar ningún documento, para que la estructura de departamentos gobierne todo lo que venga después. Especificación: [docs/hitos/hito_1_identidad_departamentos_y_seguridad.md](docs/hitos/hito_1_identidad_departamentos_y_seguridad.md).

Se desarrolló en ocho pasos, cada uno con su commit y con PHPStan, Deptrac y los tests en verde.

### 1. Primitivas compartidas (`Shared`)

- `Uuid`, una clase base de value object para identificadores. Los identificadores nuevos son UUIDv7 y los genera quien despacha el comando, de modo que conoce el id sin esperar a la base de datos.
- `Clock`, un puerto para obtener la hora actual. Permite fijar el tiempo en los tests.
- Interfaces `CommandBus`, `QueryBus` y `EventBus`, con su implementación sobre Messenger.

### 2. Dominio de `IdentityAccess`

Modelo en PHP puro, con tests unitarios:

- **`Department`**: identificador, código y nombre, activo o inactivo. El código (por ejemplo `COMERCIAL`) es inmutable una vez creado y sigue el patrón `^[A-Z0-9_]{2,32}$`. Solo el nombre se puede editar.
- **`User`**: email, nombre, rol, contraseña cifrada y uno o varios departamentos. Al reasignar departamentos se eliminan duplicados y se rechazan los inactivos.
- **`Role`**: `ROLE_ADMIN`, `ROLE_MANAGER` y `ROLE_USER`. La jerarquía (un administrador también es manager y usuario) se define solo aquí: `security.yaml` no tiene `role_hierarchy`.
- **`PlainPassword`**: exige al menos 12 caracteres.
- **Puertos**: `UserRepository`, `DepartmentRepository`, `PasswordHasher` e `IdentityProviderInterface`, este último pensado para integrar LDAP u OIDC en el Hito 5.

### 3. Persistencia

- Mapeo Doctrine en XML y tipos propios para los value objects (`UserId`, `Email`, `DepartmentCode`…).
- Tablas `departments`, `users` y `user_departments`, con una restricción `CHECK` sobre el rol.
- Los repositorios solo persisten. El `flush` lo hace el bus de comandos al cerrar la transacción.

### 4. Casos de uso

| Departamentos | Usuarios |
|---|---|
| `CreateDepartment`, `UpdateDepartment` | `RegisterUser`, `UpdateUserProfile` |
| `DeactivateDepartment`, `ReactivateDepartment` | `ReassignUserDepartments`, `ResetUserPassword` |
| `ListDepartments`, `GetDepartment` | `DeactivateUser`, `ReactivateUser`, `ListUsers`, `GetUser` |

- Cada handler vuelve a comprobar que quien actúa es administrador (defensa en profundidad), aunque el controlador ya lo haya verificado.
- Un administrador no puede desactivarse ni quitarse el rol de administrador a sí mismo, para que la organización no se quede sin administradores por error.
- Cada cambio publica un evento de integración (12 en total), y solo cuando algo cambia de verdad.
- Las consultas leen con SQL directo (DBAL) y devuelven vistas de solo lectura.
- **`SecurityContext`** vive en `IdentityAccess\Application\Security`: es inmutable y contiene el usuario, su email, su rol y sus departamentos autorizados. Solo cuenta los departamentos activos, y ese filtro se aplica en la consulta SQL.

### 5. Seguridad con Symfony

- **Inicio de sesión** por formulario, con protección CSRF y bloqueo tras 5 intentos fallidos en 15 minutos.
- **El `SecurityContext` se reconstruye desde la base de datos en cada petición.** Si un administrador cambia los departamentos de un usuario, el cambio se aplica en su siguiente petición sin que tenga que volver a entrar. `CurrentSecurityContextProvider` se reinicia entre peticiones, porque el worker de FrankenPHP reutiliza el proceso.
- **La sesión se invalida** si el usuario se desactiva, cambia de rol o cambia de contraseña. En la sesión no se guarda el hash de la contraseña, solo una huella para detectar el cambio.
- Los controladores reciben el `SecurityContext` como argumento.
- **`DepartmentAccessVoter`** responde a la pregunta «¿puede este usuario acceder a recursos de este departamento?».
- Reglas de acceso: `/login` y `/health` son públicas, `/admin` exige `ROLE_ADMIN` y el resto exige `ROLE_USER`.

### 6. Auditoría inmutable (`AuditCompliance`)

- Tabla `audit_logs` con los campos de la especificación: `event_id`, `timestamp_utc`, `user_id`, `user_email`, `department_ids_snapshot`, `action_type`, `resource_id` y `metadata_json`.
- Un auditor escucha los 12 eventos de `IdentityAccess` y escribe una fila por cada uno: inicios de sesión correctos y fallidos (con IP y navegador), altas, cambios de rol, reasignaciones de departamento, etc. Cada fila guarda una foto de los departamentos que tenía en ese momento quien actuó.
- La fila de auditoría se escribe **en la misma transacción** que el cambio. Si la auditoría falla, el cambio no se guarda.
- **Inmutabilidad**: unos triggers de PostgreSQL rechazan cualquier `UPDATE`, `DELETE` o `TRUNCATE` sobre la tabla, y Doctrine la trata como de solo lectura. La separación de roles de base de datos (propietario frente a aplicación) queda para el Hito 6.

### 7. Interfaz de administración

- Pantallas en `/admin` hechas con Twig y Live Components, sin frameworks CSS externos:
  - **Usuarios**: listado con búsqueda, filtros por departamento, rol y estado, y paginación de 25 en 25. Alta, edición de perfil y cambio de contraseña.
  - **Departamentos**: listado con búsqueda y filtro de inactivos, alta y edición. El código se pasa a mayúsculas al escribirlo y no se puede cambiar al editar.
  - **Reasignación de departamentos** con vista previa antes de guardar, por ejemplo `+Taller −Comercial`.
- Las peticiones internas de los Live Components van por `/admin/_components`, así que las protege la misma regla de acceso. Además, cada componente exige `ROLE_ADMIN` por sí mismo.
- **Las contraseñas nunca pasan por un Live Component.** Esos componentes guardan su estado en el HTML de la página, así que los formularios con contraseña se envían de forma clásica al controlador.

### 8. Comando de primer arranque y criterios de aceptación

- **`kerno:identity:create-admin`** crea el administrador inicial. Acepta `--email`, `--name` y `--password`, o pide los datos de forma interactiva sin mostrar la contraseña. Aplica las mismas validaciones que la interfaz web, y el alta queda auditada con un actor anónimo, porque no hay ningún usuario conectado.
- **`Hito1AcceptanceTest`** recorre los cuatro criterios de aceptación de principio a fin, partiendo de una base de datos vacía:
  1. Un administrador crea los departamentos Dirección, Comercial y Taller y dos usuarios con departamentos distintos desde la web.
  2. Con un usuario conectado, el administrador le cambia los departamentos y la siguiente petición del usuario ya refleja el nuevo `SecurityContext`, sin volver a iniciar sesión.
  3. El cambio queda en `audit_logs` con el actor, su foto de departamentos y el antes y el después, y la fila no se puede modificar.
  4. Un usuario y un manager reciben `403` en todas las rutas de administración, y sus intentos de operar no cambian nada.

## Hito 2A: ingesta documental, extracción y chunking semántico

Objetivo: que un responsable suba documentos de su departamento y queden extraídos, troceados por su estructura e indexados con vectores y texto, listos para la búsqueda del Hito 3. Especificación: [docs/hitos/hito_2_pipeline_de_ingesta_documental.md](docs/hitos/hito_2_pipeline_de_ingesta_documental.md). El Hito 2 se divide en dos partes: el 2A usa la subida manual como única fuente, y el 2B añadirá los conectores de Google Drive y SharePoint.

Se desarrolló en ocho pasos, más uno previo que fijó las versiones de los servicios y grabó respuestas reales de Docling como fixtures (`tests/Fixtures/Docling`). Cada paso tiene su commit y PHPStan, Deptrac y los tests en verde.

### 1. Preparación

- `TransactionRunner` en `Shared`: transacción explícita para el procesamiento asíncrono, que no pasa por `command.bus`.
- `AuditCompliance` puede depender de la capa `Application` de `DocumentIngestion`, para auditar sus eventos.
- Configuración en `.env`: tiempos de Docling, modelo, dimensiones y lote de embeddings, y raíz del almacenamiento (`DOCUMENT_STORAGE_DIR`).

### 2. Dominio de `DocumentIngestion` y `StructuralChunker`

- **`Document`**: agregado con la máquina de estados `pending → extracting → embedding → indexed`, `failed` con su motivo (`FailureReason`), reprocesado hacia `pending` con una nueva *generación* y borrado lógico. Acepta PDF, DOCX, XLSX y PPTX de hasta 50 MB.
- Value objects como `ContentHash` (SHA-256), `FileName` saneado y `StorageKey`, construida solo con identificadores para que un nombre de archivo no pueda elegir la ruta.
- **Puertos**: `DocumentRepository`, `DocumentStorage`, `DocumentExtractor`, `EmbeddingGenerator`, `TokenCounter` y `ChunkIndex`. Sus excepciones distinguen los fallos permanentes (un archivo cifrado) de los transitorios (un servicio que no responde).
- **`StructuralChunker`** trocea siguiendo la estructura del documento:
  - Un fragmento nunca mezcla secciones; la ruta de encabezados viaja en `section_path`.
  - Dentro de cada sección acumula bloques hasta unos 650 tokens, sin pasar de 800.
  - Una tabla nunca se corta a mitad de fila: si no cabe, se parte en grupos de filas y cada grupo repite la cabecera.
  - Cada fragmento empieza con las últimas frases completas del anterior de la misma sección (un 12 % de solape).

### 3. Persistencia

- Tabla `documents` con `CHECK` sobre estados, formatos, hash y contadores, y un índice único parcial por departamento y hash que impide duplicados.
- Tabla `document_chunks`, fuera del ORM:
  - `embedding vector(768)` con índice HNSW de coseno.
  - `content_tsv`, un `tsvector` generado en castellano: `section_path` con peso A y el contenido con peso B, e índice GIN.
  - Metadatos de cita (archivo, formato y sección) y páginas de inicio y fin.
  - `department_id` en cada fragmento. Una clave foránea compuesta obliga a que coincida con el del documento, porque es la columna por la que se pre-filtrará la búsqueda vectorial.
- Los fragmentos de un documento se sustituyen de forma atómica: reprocesar no deja fragmentos de la versión anterior.
- Las consultas (`DocumentReadModel`) filtran en SQL por los departamentos del `SecurityContext`.

### 4. Adaptadores

- **`LocalDocumentStorage`**:
  - Guarda cada archivo en `{departamento}/{documento}/original.{ext}`.
  - Escribe de forma atómica y con permisos restringidos.
  - Rechaza cualquier ruta que, resuelta, salga de la carpeta del departamento (por ejemplo, a través de enlaces simbólicos).
- **`DoclingHttpExtractor`** usa la API asíncrona de `docling-serve`:
  - Envía el archivo en streaming y consulta el estado hasta `DOCLING_CONVERSION_TIMEOUT` (15 minutos por defecto).
  - `DoclingDocumentMapper` convierte la respuesta en elementos con su página, nivel de sección y tablas. Para ello conserva el orden de lectura, las hojas de los XLSX y los títulos de diapositiva de los PPTX.
- **`OllamaEmbeddingGenerator`**:
  - Pide los vectores a `/api/embed` por lotes, con `nomic-embed-text`.
  - Rechaza la respuesta si un vector no tiene las dimensiones esperadas.
- `ApproximateTokenCounter` estima 3 caracteres por token, valor medido con `nomic-embed-text` sobre texto en castellano.
- `GET /health` comprueba también Docling.
- Los tests contra los contenedores reales forman el grupo `external`, que se excluye por defecto.

### 5. Casos de uso

- **`UploadDocument`**, **`ReprocessDocument`** y **`DeleteDocument`** en `command.bus`. Exigen `ROLE_MANAGER` y pertenecer al departamento del documento. Un documento de otro departamento se trata como inexistente, también para un administrador.
- La subida:
  - Decide el formato por el tipo MIME que el servidor detecta en el contenido, no por el que declara el navegador.
  - Calcula el SHA-256 y rechaza un archivo que ya exista en el mismo departamento. En otro departamento es una copia independiente.
  - Guarda el original y deja en cola un mensaje `ProcessDocument` con la generación del documento.
- **`ProcessDocument`** (en `ingestion.bus`) extrae, trocea, pide los embeddings y guarda los fragmentos:
  - Trabaja en transacciones cortas.
  - Reconstruye el `SecurityContext` de quien pidió el procesamiento con sus departamentos de ese momento.
  - Si un reintento llega tras una extracción correcta, reutiliza el resultado guardado de esa generación.
  - Descarta los mensajes repetidos, los de una generación anterior y los de documentos borrados.
- Consultas `ListDocuments` y `GetDocument`.
- Eventos `DocumentUploaded`, `DocumentIndexed`, `DocumentIngestionFailed`, `DocumentReprocessRequested` y `DocumentDeleted`.

### 6. Cola asíncrona y worker

- Transporte `async_ingestion` (Doctrine) para `ProcessDocument`, con tres reintentos a los 30 segundos, 2 minutos y 8 minutos. Un fallo permanente no se reintenta.
- `IngestionFailureListener`: cuando un mensaje agota los reintentos, marca el documento como `failed` con el motivo original (`timeout` o `service_unavailable`) sin detener el worker.
- Servicio `worker` en [compose.override.yaml](compose.override.yaml): ejecuta `messenger:consume async_ingestion` y se reinicia cada hora o al pasar de 256 MB.

### 7. Auditoría de la ingesta

- Cinco nuevos tipos de acción en `audit_logs`: `DOCUMENT_UPLOADED`, `DOCUMENT_INDEXED`, `DOCUMENT_INGESTION_FAILED`, `DOCUMENT_REPROCESS_REQUESTED` y `DOCUMENT_DELETED`.
- Cada fila lleva el documento, el actor con su foto de departamentos y metadatos autocontenidos, como el nombre de archivo, el estado anterior o el número de fragmentos borrados.
- Como en el Hito 1, la fila se escribe en la misma transacción que el cambio: sin registro de auditoría, el indexado no se confirma.

### 8. Interfaz `/documents` y comando de reprocesado

- **`/documents`** (`ROLE_USER`):
  - **Listado**: solo con los documentos de los departamentos del usuario, filtrable por departamento y estado. Es un Live Component que se vuelve a pintar cada 3 segundos (`data-poll`) solo mientras algún documento visible está en cola o procesándose.
  - **Ficha**: estado, progreso o motivo del fallo, formato, hash, tamaño, páginas, fragmentos y modelo.
  - **Descarga del original**: en streaming.
- **Subida** de varios archivos a la vez (solo `ROLE_MANAGER`):
  - El selector se limita a los departamentos activos del usuario.
  - Un archivo cuyo contenido no es PDF, DOCX, XLSX ni PPTX se rechaza aunque la extensión lo parezca.
  - Un duplicado enlaza al documento existente.
  - PHP admite subidas de hasta 55 MB ([docker/php/uploads.ini](docker/php/uploads.ini)).
- Reprocesar y borrar exigen `ROLE_MANAGER` y token CSRF. Un documento de otro departamento responde `404` en todas las rutas, también a un administrador.
- **`kerno:documents:reprocess`** vuelve a poner en cola documentos fallidos (`--status=failed`) o atascados (`--stuck`: en extracción o embeddings sin cambios desde hace más de `--stuck-minutes`, 15 por defecto). Admite `--department` y `--dry-run`.
  - Actúa en nombre de un responsable (`--as`) y solo sobre sus departamentos, así que el reprocesado queda auditado con una persona real.
- **`Hito2AAcceptanceTest`** recorre el hito de principio a fin sobre PostgreSQL:
  - Subida de los cuatro formatos y procesamiento con `messenger:consume`.
  - Fragmentos con su vector, su `tsvector` ponderado y sus metadatos de cita.
  - Deduplicación dentro del departamento y copia independiente en otro.
  - Reprocesado tras un fallo sin duplicar fragmentos, y borrado.
  - Aislamiento frente a un empleado y a un administrador de otro departamento.
  - Las cinco acciones en `audit_logs`.

## Calidad y tests

Antes de dar por terminada cualquier tarea, deben pasar las tres comprobaciones:

```bash
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app vendor/bin/deptrac analyse
docker compose exec app bin/phpunit
```

Los tests usan la base de datos `kerno_test`, que se prepara una vez:

```bash
docker compose exec app php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec app php bin/console doctrine:migrations:migrate --env=test --no-interaction
```

Cada test se ejecuta dentro de una transacción que se deshace al terminar (`dama/doctrine-test-bundle`), así que los tests no dejan datos.

| Carpeta | Qué prueba |
|---|---|
| `tests/Unit` | Dominio y piezas aisladas, sin base de datos |
| `tests/Integration` | Casos de uso, repositorios, seguridad, auditoría, cola de Messenger y consola, con el contenedor de Symfony y PostgreSQL |
| `tests/Functional` | Peticiones HTTP completas: login, administración, documentos, Live Components y criterios de aceptación |
| `tests/External` | Adaptadores contra los contenedores reales de Docling y Ollama. Se excluyen por defecto: `bin/phpunit --group external` |

En los demás tests, Docling, Ollama, el almacenamiento y la cola se sustituyen por dobles deterministas de `tests/Support`.

Al cierre del Hito 1 había 237 tests. Al cierre del Hito 2A hay 588 tests, y PHPStan y Deptrac terminan sin errores.

## Hoja de ruta

| Hito | Contenido |
|---|---|
| 0 | Cimientos, entorno reproducible y guardarraíles (hecho, con las partes pendientes indicadas arriba) |
| 1 | Identidad, departamentos, seguridad y auditoría (hecho) |
| 2 | [Pipeline de ingesta documental](docs/hitos/hito_2_pipeline_de_ingesta_documental.md). 2A: subida manual, extracción, troceado e indexado (hecho). 2B: conectores de Google Drive y SharePoint con sincronización programada (Scheduler), siguiente paso |
| 3 | [Motor RAG seguro y chat con citas](docs/hitos/hito_3_motor_rag_seguro_y_chat_streaming_sse.md) en streaming |
| 4 | [Generador de presupuestos y propuestas](docs/hitos/hito_4_generador_de_presupuestos_y_propuestas.md) |
| 5 | [Adaptador SMB/NAS y empaquetado para instalar en cliente](docs/hitos/hito_5_adaptador_local_smb_y_empaquetado_appliance.md) |
| 6 | [Piloto interno, auditoría y endurecimiento](docs/hitos/hito_6_piloto_interno_auditor_a_y_endurecimiento.md) |

## Licencia

GNU GPL v3. Ver [LICENSE](LICENSE).
