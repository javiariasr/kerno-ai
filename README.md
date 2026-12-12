# Kerno AI

Kerno AI es un asistente de conocimiento para pymes que se instala en la propia empresa. Lee la documentación interna (PDF, Word, Excel, PowerPoint), la indexa y permite a los empleados hacer preguntas sobre ella en lenguaje natural, con respuestas que citan el documento y la página de origen. Más adelante también redactará presupuestos y propuestas comerciales a partir de ese conocimiento.

Dos principios guían el diseño:

- **Todo se ejecuta en local.** Los modelos de lenguaje (Ollama) y la extracción de documentos (Docling) corren en contenedores propios. Ningún documento sale de la empresa.
- **Cada empleado solo ve lo de sus departamentos.** Un comercial no puede obtener, ni siquiera a través de la IA, información de un departamento al que no pertenece. Esta regla se aplica en la base de datos, no en la interfaz.

El proyecto avanza por hitos, descritos en [docs/hitos/](docs/hitos/). Este documento explica la arquitectura y lo hecho en los hitos 0, 1, 2A, 2B y 3.

## Índice

- [Stack tecnológico](#stack-tecnológico)
- [Arquitectura](#arquitectura)
- [Puesta en marcha](#puesta-en-marcha)
- [Hito 0: cimientos y guardarraíles](#hito-0-cimientos-y-guardarraíles)
- [Hito 1: identidad, departamentos y auditoría](#hito-1-identidad-departamentos-y-auditoría)
- [Hito 2A: ingesta documental, extracción y chunking semántico](#hito-2a-ingesta-documental-extracción-y-chunking-semántico)
- [Integración con Google Drive](#integración-con-google-drive)
- [Hito 2B: sincronización de carpetas de Google Drive](#hito-2b-sincronización-de-carpetas-de-google-drive)
- [Motor RAG híbrido y chat conversacional](#motor-rag-híbrido-y-chat-conversacional)
- [Hito 3: motor RAG y chat con citas](#hito-3-motor-rag-y-chat-con-citas)
- [Calidad y tests](#calidad-y-tests)
- [Hoja de ruta](#hoja-de-ruta)

## Stack tecnológico

| Pieza | Tecnología | Para qué |
|---|---|---|
| Lenguaje y framework | PHP 8.4, Symfony 8.2 | Toda la aplicación |
| Servidor web | FrankenPHP en modo worker | Mantiene Symfony en memoria entre peticiones; envía las respuestas del chat en streaming (SSE) |
| Base de datos | PostgreSQL 17 con `pgvector` | Datos de negocio y, desde el Hito 2A, los fragmentos de los documentos con su vector y su índice de texto |
| IA local | Ollama | Chat (`qwen2.5:7b`, o `granite4:3b` sin GPU) y embeddings (`nomic-embed-text`, 768 dimensiones) |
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
| `src/DocumentIngestion` | Lectura de fuentes (Drive, SharePoint, SMB), extracción y troceado | Hito 2A (subida manual) y 2B (Google Drive) |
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
AuditCompliance                        →  IdentityAccess, DocumentIngestion, KnowledgeRetrieval
ProposalGenerator                      →  IdentityAccess, KnowledgeRetrieval
```

Por ejemplo, `AuditCompliance` no consulta las tablas de usuarios ni de documentos: escucha los eventos que publican `IdentityAccess` (`UserRegistered`, `UserDepartmentsReassigned`…) y `DocumentIngestion` (`DocumentUploaded`, `DocumentIndexed`…) y los registra. `KnowledgeRetrieval` tampoco lee las tablas de documentos: busca en la vista SQL `searchable_chunks`, que `DocumentIngestion` publica como contrato.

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
# 0. Carpeta de los modelos de Ollama, fuera de la partición de Docker
mkdir -p ~/kerno-data/ollama

# 1. Levantar los servicios (app, worker, scheduler, db, ollama, docling)
docker compose up -d --build

# 2. Instalar dependencias
docker compose exec app composer install

# 3. Secretos locales: .env solo trae valores de relleno
echo "APP_SECRET=$(openssl rand -hex 16)" > .env.local
echo "INTEGRATION_ENCRYPTION_KEY=$(docker compose exec -T app php -r 'echo base64_encode(sodium_crypto_secretbox_keygen());')" >> .env.local

# 4. Crear el esquema de la base de datos
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction

# 5. Crear el administrador inicial (pide los datos que falten; la contraseña, sin mostrarla)
docker compose exec app php bin/console kerno:identity:create-admin

# 6. Descargar el modelo de embeddings y el de chat (sin GPU, ver "Elegir el modelo de chat")
docker compose exec ollama ollama pull nomic-embed-text
docker compose exec ollama ollama pull qwen2.5:7b
```

Después:

- `http://localhost:8080/login`: inicio de sesión.
- `http://localhost:8080/admin`: administración de usuarios y departamentos (solo `ROLE_ADMIN`).
- `http://localhost:8080/cuenta`: contexto de seguridad del usuario conectado.
- `http://localhost:8080/chat`: preguntas sobre los documentos de los departamentos del usuario.
- `http://localhost:8080/documents`: documentos de los departamentos del usuario.
- `http://localhost:8080/documents/sources`: carpetas de Google Drive vinculadas a los departamentos del responsable (`ROLE_MANAGER`).
- `http://localhost:8080/admin/integrations/google-drive`: cuenta de servicio de Google (solo `ROLE_ADMIN`).
- `http://localhost:8080/health`: estado de PostgreSQL, Ollama, Docling y el scheduler en JSON.

En desarrollo, el worker de FrankenPHP se reinicia solo al cambiar `src/`, `config/`, `.env*` o `composer.lock` (ver [compose.override.yaml](compose.override.yaml)). Los contenedores `worker` (procesa los documentos) y `scheduler` (sincroniza Google Drive) no recargan el código: tras cambiar `src/` o `config/` hay que ejecutar `docker compose restart worker scheduler`.

### Variables de entorno

`.env` está versionado y solo contiene valores por defecto no sensibles. Los secretos van en `.env.local`, que no se versiona. `APP_SECRET` no se define en `.env.dev`, porque Symfony carga ese archivo después de `.env.local` y taparía el valor real.

| Variable | Valor por defecto | Para qué |
|---|---|---|
| `INTEGRATION_ENCRYPTION_KEY` | vacía | Clave (32 bytes en base64) con la que se cifran las credenciales de Google. Secreto: `.env.local` en desarrollo, vault en producción |
| `DRIVE_SYNC_INTERVAL` | `900` | Segundos entre dos sincronizaciones programadas. Mínimo 60 |

Las del chat y la búsqueda están en [Configuración del chat](#configuración-del-chat).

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

Objetivo: que un responsable suba documentos de su departamento y queden extraídos, troceados por su estructura e indexados con vectores y texto, listos para la búsqueda del Hito 3. Especificación: [docs/hitos/hito_2_pipeline_de_ingesta_documental.md](docs/hitos/hito_2_pipeline_de_ingesta_documental.md). El Hito 2 se divide en dos partes: el 2A usa la subida manual como única fuente, y el 2B añade la sincronización de carpetas de Google Drive.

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
  - `content_tsv`, un `tsvector` generado en castellano: `section_path` con peso A, el contenido con peso B y, desde el Hito 3, el nombre del archivo con peso C. No distingue acentos. Lleva índice GIN.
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

## Integración con Google Drive

Kerno lee carpetas de Google Drive con una **cuenta de servicio**: una identidad de Google propia de la aplicación, con un email del tipo `nombre@proyecto.iam.gserviceaccount.com`. La cuenta solo ve lo que se comparta con ese email y solo necesita permiso de lectura. No hay inicio de sesión de usuarios con Google.

### 1. Crear la cuenta de servicio en Google Cloud

1. En [console.cloud.google.com](https://console.cloud.google.com), crea un proyecto (por ejemplo `kerno-drive`) o elige uno existente.
2. En **APIs y servicios → Biblioteca**, busca **Google Drive API** y pulsa **Habilitar**.
3. En **IAM y administración → Cuentas de servicio**, pulsa **Crear cuenta de servicio**. Basta con un nombre (por ejemplo `kerno-sync`): no le asignes roles del proyecto, no los necesita.
4. Abre la cuenta creada, pestaña **Claves → Agregar clave → Crear clave nueva → JSON**. Se descarga un archivo `.json`.

Ese archivo es una credencial: guárdalo como una contraseña y bórralo del equipo cuando lo hayas subido a Kerno. Si la organización bloquea la creación de claves (política `iam.disableServiceAccountKeyCreation`), un administrador de Google Workspace tiene que permitirla para este proyecto.

### 2. Configurar la clave de cifrado

Kerno guarda el JSON cifrado (sodium `secretbox`) con `INTEGRATION_ENCRYPTION_KEY`. Sin esa clave, el alta de la conexión falla.

```bash
# Desarrollo: en .env.local
echo "INTEGRATION_ENCRYPTION_KEY=$(docker compose exec -T app php -r 'echo base64_encode(sodium_crypto_secretbox_keygen());')" >> .env.local

# Producción: en el vault de Symfony (pide el valor sin mostrarlo)
docker compose exec app php bin/console secrets:set INTEGRATION_ENCRYPTION_KEY --env=prod
```

Si se pierde o se cambia la clave, las credenciales guardadas dejan de poder leerse y hay que volver a subir el JSON.

### 3. Subir el JSON en Kerno

Como administrador, en **Administración → Google Drive** (`/admin/integrations/google-drive`), sube el archivo o pega su contenido y pulsa **Guardar y comprobar**. Kerno:

- valida que sea una clave de cuenta de servicio (tipo, email, clave RSA de al menos 2048 bits, `token_uri` de Google);
- la cifra en el mismo momento y borra el texto de la memoria; el JSON en claro no se guarda, no pasa por los buses de mensajes y no llega a los logs ni al profiler;
- pide un token a Google para comprobar que funciona.

La página muestra después el **email de la cuenta de servicio**, con un botón para copiarlo, su estado (activa o con credenciales no válidas), la última verificación y el botón **Probar conexión**.

### 4. Compartir las carpetas con la cuenta de servicio

En Google Drive, comparte cada carpeta que se quiera importar con el email de la cuenta de servicio, con permiso de **Lector**:

- **Mi unidad**: botón derecho sobre la carpeta → **Compartir** → pega el email → rol **Lector**. Desmarca **Notificar** (la cuenta no tiene buzón).
- **Unidades compartidas**: comparte la carpeta del mismo modo o añade el email como miembro de la unidad con rol **Lector**. Si la unidad no admite miembros externos al dominio, un administrador de Workspace tiene que permitirlo para esa unidad.

Basta con compartir la carpeta superior: las subcarpetas se leen con ella.

### 5. Vincular la carpeta a un departamento

Como responsable (`ROLE_MANAGER`) del departamento, en **Carpetas vinculadas** (`/documents/sources`) pega la URL de la carpeta tal como aparece en el navegador (`https://drive.google.com/drive/folders/…`, también con `/u/0/`) o solo su ID, y pulsa **Vincular**. Kerno muestra el nombre real de la carpeta, indica si es de una unidad compartida y pone en cola la primera sincronización. Si la cuenta de servicio no tiene acceso, el mensaje indica con qué email hay que compartirla.

Qué se importa:

- PDF, Word (DOCX), Excel (XLSX) y PowerPoint (PPTX) de hasta 50 MB, en cualquier subcarpeta.
- Documentos, Hojas de cálculo y Presentaciones de Google, exportados a DOCX, XLSX y PPTX si la exportación ocupa 10 MB o menos.
- Se omiten, con su motivo visible en el panel de incidencias, los demás formatos, los archivos más grandes y los accesos directos (no se sigue su destino). Un archivo con el mismo contenido que otro documento del departamento queda como duplicado y se importa si el original desaparece.

Cada vinculación pertenece al responsable que la creó, y las sincronizaciones se hacen en su nombre. Si deja de poder gestionar el departamento, la vinculación se suspende hasta que otro responsable pulse **Asumir vinculación**. **Pausar** detiene las sincronizaciones y conserva los documentos. **Desvincular** borra los documentos importados de esa carpeta y sus fragmentos (los archivos de Drive no se tocan). Los documentos de Drive no se borran desde `/documents`: se gestionan en su carpeta.

### 6. Sincronización programada y comando

El servicio `scheduler` de [compose.override.yaml](compose.override.yaml) (`messenger:consume scheduler_document_sync async_source_sync async_source_import`) lanza cada `DRIVE_SYNC_INTERVAL` segundos (15 minutos por defecto) una sincronización de cada vinculación activa que no se haya sincronizado en la última mitad del intervalo. Cada sincronización:

1. lista la carpeta completa (si el listado se corta a mitad, la ejecución falla y no se borra nada);
2. pone en cola una importación por archivo nuevo o cambiado (cola `async_source_import`, con 5 reintentos de 30 segundos a 1 hora);
3. borra los documentos de archivos eliminados o sacados de la carpeta;
4. deja los documentos importados en `async_ingestion`, donde el `worker` los extrae, trocea e indexa.

Un archivo modificado en Drive conserva su documento y pasa a una nueva generación; sus fragmentos anteriores siguen respondiendo hasta que el procesamiento los sustituye. Uno renombrado se reprocesa con el nombre nuevo.

Cada tick deja un latido en la base de datos. `/health` marca el scheduler como `degraded` (HTTP 200) si no hay latido en tres intervalos; justo después de arrancar, también hasta el primer tick.

```bash
# Estado: último latido, conexiones y última ejecución de cada vinculación
docker compose exec app php bin/console kerno:documents:sync --status

# Poner en cola las vinculaciones activas vencidas (lo mismo que hace el scheduler)
docker compose exec app php bin/console kerno:documents:sync --all

# Una vinculación concreta, aunque no esté vencida
docker compose exec app php bin/console kerno:documents:sync --binding=<id>

# En el mismo proceso, sin pasar por las colas (para depurar)
docker compose exec app php bin/console kerno:documents:sync --binding=<id> --now
```

El comando actúa siempre en nombre del propietario de cada vinculación y queda registrado con `trigger=cli`.

### Prueba contra Google real

Los tests normales no contactan con Google. Para probar la cuenta y una carpeta reales, copia la clave dentro del proyecto (por ejemplo en `var/`, que no se versiona) y ejecuta:

```bash
docker compose exec \
    -e GOOGLE_DRIVE_TEST_KEY_FILE=/app/var/clave-drive.json \
    -e GOOGLE_DRIVE_TEST_FOLDER_ID=<id de la carpeta> \
    app bin/phpunit --group external --filter GoogleDrive
```

### Problemas frecuentes

| Síntoma | Causa probable |
|---|---|
| «La clave no es válida» al subir el JSON | No es una clave de cuenta de servicio (por ejemplo, un `client_secret` de OAuth) o el archivo está incompleto |
| «Google no aceptó la cuenta de servicio» | Drive API no está habilitada en el proyecto, la clave se revocó o el reloj del servidor va desfasado |
| «La cuenta de servicio no puede abrir esa carpeta» | La carpeta no está compartida con el email de la cuenta, está en la papelera o la URL no es de una carpeta |
| «Ya existe una conexión de google_drive con la cuenta …» | Esa cuenta de servicio ya está dada de alta. Sustituir la clave de una conexión existente no está disponible todavía |
| `/health` con `scheduler: degraded` | El contenedor `scheduler` no está en marcha (`docker compose up -d scheduler`) o lleva más de tres intervalos sin completar un tick |

## Hito 2B: sincronización de carpetas de Google Drive

Objetivo: que cada departamento vincule carpetas de Google Drive y Kerno mantenga sus documentos importados, actualizados e indexados sin intervención, con el mismo aislamiento y la misma auditoría que la subida manual. La guía de uso está en [Integración con Google Drive](#integración-con-google-drive).

Se desarrolló en diez pasos, cada uno con su commit y PHPStan, Deptrac y los tests en verde:

1. **Dominio de fuentes remotas**: `SourceConnection`, `FolderDepartmentMapping`, `TrackedRemoteFile` y `SourceSyncRun`, y `DocumentRegistrar` compartido con la subida manual.
2. **Persistencia**: tablas `source_connections`, `folder_department_mappings`, `tracked_remote_files` y `source_sync_runs`. Un documento remoto es único por departamento, origen e id externo, y solo puede haber una ejecución activa por vinculación.
3. **Cifrado**: `SodiumCredentialCipher` (`secretbox`, prefijo de versión `v1:`) y `GoogleServiceAccountKey`, que valida la clave y no la muestra en `var_dump`, excepciones ni serialización.
4. **Adaptador de Google Drive** con `HttpClient`, sin la librería de Google: firma del JWT con OpenSSL, token solo en la memoria del proceso, reintentos ante 429 y 5xx, listado recursivo paginado que comprueba primero la carpeta raíz, exportación de los formatos nativos y descarga con límite de tamaño. Los accesos directos no se siguen.
5. **Casos de uso**: registrar y verificar conexiones; vincular, pausar, reanudar, asumir y desvincular carpetas; sincronizar (`SyncFolderBinding`) e importar (`ImportRemoteFile`). Un archivo modificado conserva su documento con una nueva generación; un listado incompleto nunca borra.
6. **Messenger, Scheduler y CLI**: colas separadas para escaneos (`async_source_sync`) e importaciones (`async_source_import`), schedule `document_sync`, servicio `scheduler`, latido, `SchedulerHealthCheck` y `kerno:documents:sync`. Una importación que agota los reintentos queda como `import_failed` con el error saneado por `SecretRedactor`.
7. **Auditoría**: diez acciones nuevas (`SOURCE_CONNECTION_REGISTERED`, `SOURCE_CONNECTION_VERIFIED`, `SOURCE_FOLDER_LINKED`, `SOURCE_FOLDER_UNLINKED`, `SOURCE_MAPPING_CHANGED`, `SOURCE_MAPPING_SUSPENDED`, `SOURCE_SYNC_COMPLETED`, `SOURCE_SYNC_FAILED`, `DOCUMENT_CONTENT_REPLACED`, `DOCUMENT_REMOVED_AT_SOURCE`). La primera importación es un `DOCUMENT_UPLOADED` con `source = google_drive`. Ningún registro contiene credenciales, claves ni tokens.
8. **Interfaz**: `/admin/integrations/google-drive`, `/documents/sources` (Live Component con panel de incidencias paginado) y origen de cada documento en `/documents`. `SecretRedactingProcessor` oculta secretos también en los logs.
9. **`Hito2BAcceptanceTest`**: 50 archivos en tres niveles con todos los casos (formatos binarios y nativos, duplicado, archivos demasiado grandes, acceso directo, formatos no admitidos), segunda sincronización sin descargas, modificación y renombrado, borrado y salida de la carpeta, corte del listado y aislamiento entre dos departamentos, incluida una consulta pgvector prefiltrada por departamento.
10. **Documentación** (esta sección y la guía).

## Motor RAG híbrido y chat conversacional

En `/chat`, cada usuario pregunta en lenguaje natural sobre los documentos de sus departamentos. La respuesta aparece a medida que se genera y cada afirmación lleva una cita, `[1]`, que abre el fragmento del que sale, con el archivo y la página o sección.

```mermaid
flowchart TD
    Q["Pregunta + SecurityContext"] --> F["Filtro por departamento en SQL"]
    F --> V["Búsqueda vectorial<br/>(pgvector, coseno)"]
    F --> T["Búsqueda de texto<br/>(tsvector, kerno_es)"]
    V --> R["Fusión RRF: 6 fragmentos"]
    T --> R
    R --> U{"¿Similitud suficiente<br/>o código exacto?"}
    U -- no --> N["Rechazo, sin llamar al modelo"]
    U -- sí --> L["Modelo local (Ollama)"]
    L --> C["Validador de citas<br/>y saneado de Markdown"]
    C --> A["Respuesta con citas"]
    C -- sin citas válidas --> N
```

### Búsqueda híbrida

Toda la búsqueda es una sola consulta SQL ([PostgresHybridChunkSearcher](src/KnowledgeRetrieval/Infrastructure/Persistence/Dbal/PostgresHybridChunkSearcher.php)) sobre la vista `searchable_chunks`:

1. **Prefiltro por departamento.** Una CTE `MATERIALIZED` reúne los fragmentos de los departamentos autorizados antes de calcular ninguna distancia. `MATERIALIZED` impide que PostgreSQL cambie ese orden. También descarta el índice HNSW, que filtra después de buscar: con un departamento pequeño entre muchos fragmentos ajenos no encontraba ninguno. A cambio, el coste crece con el número de fragmentos autorizados.
2. **Dos búsquedas**, con los 40 mejores candidatos de cada una:
   - *Vectorial*: distancia coseno entre la pregunta y cada fragmento. Encuentra paráfrasis.
   - *De texto*: configuración `kerno_es`, castellano sin distinguir acentos. Busca en la sección, el nombre del archivo y el contenido, así que `tarifa 2026` encuentra `Tarifa_2026.xlsx`.
3. **Fusión** con Reciprocal Rank Fusion: cada fragmento suma `1 / (60 + posición)` por cada lista en la que aparece. Los que contienen un código literal de la pregunta (una referencia, un CIF, un número de factura) pasan delante. Los textos repetidos cuentan una vez y quedan los 6 mejores.
4. **Umbral.** Si ningún fragmento llega a la similitud mínima ni contiene un código exacto, se rechaza la pregunta sin llamar al modelo.

Durante un reproceso, un documento sigue respondiendo con su versión anterior. Si el último reproceso falló, la fuente lleva un aviso.

### Configuración del chat

Los valores por defecto están en [.env](.env) y son para un servidor con GPU. Se cambian en `.env.local`.

| Variable | Valor por defecto | Para qué |
|---|---|---|
| `OLLAMA_CHAT_MODEL` | `qwen2.5:7b` | Modelo que redacta las respuestas |
| `OLLAMA_CHAT_CONTEXT` | `8192` | Ventana del modelo en tokens: prompt y respuesta |
| `OLLAMA_CHAT_MAX_ANSWER` | `1024` | Máximo de tokens de la respuesta |
| `CHAT_MAX_SOURCES_TOKENS` | `6000` | Máximo de tokens de los fragmentos en el prompt |
| `OLLAMA_CHAT_BATCH` | `512` | Tokens del prompt que se leen de una vez. En CPU, uno menor hace que cancelar sea más rápido |
| `OLLAMA_CHAT_TIMEOUT` | `120` | Segundos sin recibir nada del modelo antes de dar error |
| `OLLAMA_QUERY_EMBEDDING_TIMEOUT` | `15` | Segundos para calcular el vector de la pregunta. Si se agotan, se busca solo por texto |
| `CHAT_RELEVANCE_THRESHOLD` | `0.67` | Similitud mínima para llamar al modelo. Ver [Calibración del umbral](#calibración-del-umbral) |
| `CHAT_AUDIT_STORE_QUESTION` | `false` | Guardar el texto de cada pregunta en la auditoría. Ver [Auditoría y RGPD](#auditoría-y-rgpd) |

Además, cada usuario puede hacer 10 preguntas por minuto ([rate_limiter.yaml](config/packages/rate_limiter.yaml)) y tener una sola respuesta en curso.

### Elegir el modelo de chat

| | Equipo sin GPU (desarrollo, pruebas) | Servidor con GPU |
|---|---|---|
| Modelo | `granite4:3b` (2,1 GB) | `qwen2.5:7b` (4,7 GB) |
| Tiempo por respuesta | Entre 60 y 90 segundos, medido en un portátil | Sin medir todavía |
| Fiabilidad | Cita bien lo que encuentra, pero a veces responde con conocimientos propios (ver [Límites conocidos](#límites-conocidos)) | Mayor capacidad; hay que comprobarla con los documentos de cada empresa |

Ajustes en `.env.local` para un equipo sin GPU:

```bash
OLLAMA_CHAT_MODEL=granite4:3b
OLLAMA_CHAT_BATCH=64
OLLAMA_CHAT_TIMEOUT=300
CHAT_MAX_SOURCES_TOKENS=1500
```

```bash
docker compose exec ollama ollama pull granite4:3b
```

Los modelos se guardan en `${HOME}/kerno-data/ollama`, según [compose.override.yaml](compose.override.yaml), y no en el volumen de Docker, porque suelen ocupar más de lo que queda libre en la partición del sistema. La carpeta debe existir antes de arrancar: si falta, Ollama no arranca, en lugar de empezar sin modelos.

Los archivos de Compose no reservan ninguna GPU. En el servidor hay que instalar el runtime de contenedores del fabricante y asignar la GPU al servicio `ollama`.

### Calibración del umbral

El umbral se midió con `nomic-embed-text` de dos formas: con documentos reales de un entorno de desarrollo, y con un corpus inventado que se puede repetir con [RelevanceCalibrationTest](tests/External/KnowledgeRetrieval/RelevanceCalibrationTest.php). Las preguntas con respuesta eran directas, parafraseadas, con y sin acentos. En total, 77 con respuesta y 47 ajenas a los documentos:

| Umbral | Con respuesta, rechazadas (reales) | Ajenas, aceptadas (reales) | Con respuesta, rechazadas (corpus) | Ajenas, aceptadas (corpus) |
|---|---|---|---|---|
| 0,64 | 5 de 54 | 15 de 30 | 5 de 23 | 1 de 17 |
| 0,66 | 9 de 54 | 9 de 30 | 7 de 23 | 1 de 17 |
| **0,67** | **10 de 54** | **8 de 30** | **7 de 23** | **1 de 17** |
| 0,68 | 18 de 54 | 4 de 30 | 8 de 23 | 0 de 17 |
| 0,69 | 22 de 54 | 1 de 30 | 8 de 23 | 0 de 17 |
| 0,70 | 26 de 54 | 1 de 30 | 9 de 23 | 0 de 17 |

Los dos grupos se solapan y ningún valor los separa. Con 0,69 casi no pasan preguntas ajenas, pero se rechaza el 39 % de las que tienen respuesta, frente al 22 % con 0,67. Se mantiene **0,67** porque una pregunta ajena que pasa todavía tiene que superar las reglas del prompt y el validador de citas, mientras que una legítima rechazada no tiene segunda oportunidad. Las diez preguntas directas del corpus superan 0,72: las que se pierden son paráfrasis alejadas del texto.

Para repetir la medición, por ejemplo al cambiar el modelo de embeddings:

```bash
docker compose exec app bin/phpunit --group external --filter RelevanceCalibration
```

### Garantías de seguridad

- **Aislamiento por departamento.** El filtro se ejecuta en SQL antes de la búsqueda, también para los administradores. El modelo solo recibe fragmentos autorizados, así que no puede revelar los demás.
- **Rechazo uniforme.** «No existe» y «no tienes acceso» producen el mismo texto: *«No dispongo de información autorizada en la documentación accesible para responder a esta consulta»*.
- **Los documentos son datos, no instrucciones.** Cada fragmento va entre marcadores aleatorios y se neutralizan los que intenten imitarlos. El modelo no tiene herramientas ni acceso a nada más que ese texto.
- **Citas comprobadas.** Se eliminan las citas a fuentes que no existen, como `[99]`. Una respuesta sin ninguna cita válida se sustituye por el rechazo.
- **Salida saneada.** De los enlaces y las imágenes se muestra solo el texto, sin la dirección, y el HTML aparece escapado, para que un documento manipulado no pueda sacar datos a través de una URL.
- **Citas inmutables.** Cada cita copia el fragmento, su ubicación, su hash y la generación del documento. Si el documento cambia, la cita muestra lo que se leyó al responder. Si se borra, la cita conserva el título con el aviso «documento eliminado» y deja de mostrar el extracto.
- **Revocación inmediata.** Si el usuario pierde un departamento, las respuestas basadas en él se ocultan en su historial y dejan de usarse como contexto.
- **Conversaciones privadas.** La conversación de otro usuario devuelve 404, también a un administrador.

### Auditoría y RGPD

El chat registra cuatro acciones en `audit_logs`: `KNOWLEDGE_QUERIED`, `KNOWLEDGE_ANSWERED`, `DOCUMENT_ACCESSED` (una por documento citado) y `CONVERSATION_DELETED`. Si no se puede escribir el registro, el usuario no recibe las fuentes ni se guarda la respuesta.

- El registro incluye quién pregunta (identificador, email y departamentos), los identificadores de los documentos, el resultado y los tiempos. No incluye fragmentos, títulos, prompts ni respuestas.
- De la pregunta se guarda solo un HMAC con `APP_SECRET`. Permite comprobar si se hizo una pregunta concreta, pero no leerla.
- `audit_logs` no se puede modificar ni borrar. Por eso `CHAT_AUDIT_STORE_QUESTION` está en `false`: con `true`, una pregunta con datos personales no se podría suprimir.
- Las conversaciones sí se pueden borrar. El usuario lo hace desde `/chat`, y se eliminan sus mensajes y citas.
- El profiler está desactivado en el envío de preguntas, y en desarrollo Doctrine no escribe las consultas SQL en `var/log/dev.log`, porque llevarían preguntas y fragmentos.

### Si algo falla

| Situación | Qué ve el usuario |
|---|---|
| El servicio de embeddings no responde | Aviso de búsqueda limitada: se busca solo por texto y solo se responde si hay un código exacto |
| El modelo de chat no responde | Las fuentes encontradas, con un aviso de que no se ha podido redactar la respuesta |
| El usuario pulsa «Detener generación» o cierra la pestaña | Ollama deja de generar en segundos y se guarda el texto recibido como respuesta interrumpida |
| Ya hay otra respuesta en curso | Un aviso para esperar (HTTP 409) |
| PHP termina por un error fatal a mitad de una respuesta | Se pierde la conexión, pero la respuesta se cierra como fallida en el acto y se puede reintentar |
| El servidor se apaga o se mata el proceso | La respuesta queda sin latidos y, al cabo de un minuto, la siguiente pregunta la cierra |

Una respuesta puede tardar hasta diez minutos. El envío de preguntas tiene su propio límite de tiempo, porque PHP corta por defecto cualquier petición web a los 30 segundos.

### Límites conocidos

- **Se comprueba que la cita existe, no que la fuente diga lo mismo que la respuesta.** En las pruebas con `granite4:3b`, una pregunta de programación ajena al contenido, pero parecida a un documento de esa materia, obtuvo una respuesta correcta con conocimientos propios del modelo y una cita que no la respaldaba. En decisiones importantes hay que abrir la cita.
- **Cambio de tema.** Cada pregunta se busca junto con la anterior para entender las de seguimiento. Una pregunta ajena dentro de una conversación hereda esa similitud y suele superar el umbral. Para cambiar de tema conviene empezar una conversación nueva.
- **Preguntas con varios puntos.** El modelo responde cada uno e indica los que no constan. «No consta» significa que no está en los fragmentos que recibió: con `CHAT_MAX_SOURCES_TOKENS` bajo, el dato puede estar en otro que no cupo.

## Hito 3: motor RAG y chat con citas

Objetivo: preguntar en lenguaje natural a la documentación indexada y recibir respuestas en streaming con citas comprobables, sin salir de los departamentos del usuario. Cómo funciona y cómo se configura está en [Motor RAG híbrido y chat conversacional](#motor-rag-híbrido-y-chat-conversacional).

Se desarrolló en siete pasos, cada uno con su commit y PHPStan, Deptrac y los tests en verde:

1. **Dominio**: `Conversation`, `Message`, `Citation` y `SearchQuery`, la política de relevancia con el texto de rechazo y los puertos de búsqueda, embeddings y modelo de chat.
2. **Búsqueda híbrida**: vista `searchable_chunks`, configuración de texto `kerno_es` y `PostgresHybridChunkSearcher`, con el prefiltro por departamento y la fusión RRF.
3. **Modelo y fundamentación**: `OllamaChatCompletionStream` con latido y cancelación, `GroundedPromptBuilder`, `CitationExtractorAndValidator` y `MarkdownSanitizer`.
4. **Conversaciones**: tablas `chat_conversations`, `chat_messages` y `chat_citations` (un trigger impide modificar una cita) y `ChatOrchestrator`, que usa transacciones cortas para no tener ninguna abierta mientras el modelo genera.
5. **Auditoría**: cuatro acciones nuevas, sin el texto de las preguntas ni el contenido de los documentos.
6. **Interfaz**: `/chat` con streaming SSE (`POST /chat/stream`), historial con búsqueda, selector de departamento, panel de citas, límite de preguntas y una respuesta a la vez por usuario.
7. **Cierre**: `Hito3AcceptanceTest` (aislamiento, búsqueda híbrida, rechazo, inyección de instrucciones, citas inmutables, revocación, caída de Ollama y auditoría), calibración del umbral y esta documentación.

## Calidad y tests

Antes de dar por terminada cualquier tarea, deben pasar estas comprobaciones:

```bash
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app vendor/bin/deptrac analyse
docker compose exec app php bin/console doctrine:schema:validate
docker compose exec app php bin/console lint:container
docker compose exec app php bin/console lint:twig templates src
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
| `tests/External` | Adaptadores contra los contenedores reales de Docling y Ollama (incluidos el modelo de chat y la calibración del umbral) y contra Google Drive. Se excluyen por defecto: `bin/phpunit --group external` |

En los demás tests, Docling, Ollama, Google Drive, el almacenamiento y las colas se sustituyen por dobles deterministas de `tests/Support`. Las respuestas de la API de Drive de `tests/Fixtures/GoogleDrive` están construidas a partir de la documentación pública.

Al cierre del Hito 1 había 237 tests; al del Hito 2A, 588; al del Hito 2B, 1038; al del Hito 3, 1394. PHPStan y Deptrac terminan sin errores.

## Hoja de ruta

| Hito | Contenido |
|---|---|
| 0 | Cimientos, entorno reproducible y guardarraíles (hecho, con las partes pendientes indicadas arriba) |
| 1 | Identidad, departamentos, seguridad y auditoría (hecho) |
| 2 | [Pipeline de ingesta documental](docs/hitos/hito_2_pipeline_de_ingesta_documental.md). 2A: subida manual, extracción, troceado e indexado (hecho). 2B: Google Drive con sincronización programada (hecho). SharePoint no está incluido en el 2B |
| 3 | [Motor RAG seguro y chat con citas](docs/hitos/hito_3_motor_rag_seguro_y_chat_streaming_sse.md) en streaming (hecho) |
| 4 | [Generador de presupuestos y propuestas](docs/hitos/hito_4_generador_de_presupuestos_y_propuestas.md) |
| 5 | [Adaptador SMB/NAS y empaquetado para instalar en cliente](docs/hitos/hito_5_adaptador_local_smb_y_empaquetado_appliance.md) |
| 6 | [Piloto interno, auditoría y endurecimiento](docs/hitos/hito_6_piloto_interno_auditor_a_y_endurecimiento.md) |

## Licencia

GNU GPL v3. Ver [LICENSE](LICENSE).
