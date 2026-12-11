# Kerno AI

Kerno AI es un asistente de conocimiento para pymes que se instala en la propia empresa. Lee la documentación interna (PDF, Word, Excel), la indexa y permite a los empleados hacer preguntas sobre ella en lenguaje natural, con respuestas que citan el documento y la página de origen. Más adelante también redactará presupuestos y propuestas comerciales a partir de ese conocimiento.

Dos principios guían el diseño:

- **Todo se ejecuta en local.** Los modelos de lenguaje (Ollama) y la extracción de documentos (Docling) corren en contenedores propios. Ningún documento sale de la empresa.
- **Cada empleado solo ve lo de sus departamentos.** Un comercial no puede obtener, ni siquiera a través de la IA, información de un departamento al que no pertenece. Esta regla se aplica en la base de datos, no en la interfaz.

El proyecto avanza por hitos, descritos en [docs/hitos/](docs/hitos/). Este documento explica la arquitectura y lo hecho en los hitos 0 y 1.

## Índice

- [Stack tecnológico](#stack-tecnológico)
- [Arquitectura](#arquitectura)
- [Puesta en marcha](#puesta-en-marcha)
- [Hito 0: cimientos y guardarraíles](#hito-0-cimientos-y-guardarraíles)
- [Hito 1: identidad, departamentos y auditoría](#hito-1-identidad-departamentos-y-auditoría)
- [Calidad y tests](#calidad-y-tests)
- [Hoja de ruta](#hoja-de-ruta)

## Stack tecnológico

| Pieza | Tecnología | Para qué |
|---|---|---|
| Lenguaje y framework | PHP 8.4, Symfony 8.2 | Toda la aplicación |
| Servidor web | FrankenPHP en modo worker | Mantiene Symfony en memoria entre peticiones; preparado para respuestas en streaming (SSE) |
| Base de datos | PostgreSQL 17 con `pgvector` | Datos de negocio y, desde el Hito 2, vectores para la búsqueda semántica |
| IA local | Ollama | Modelos de lenguaje y embeddings |
| Extracción documental | Docling | Convierte PDF, DOCX y XLSX en texto estructurado |
| Interfaz | Twig, Symfony UX (Turbo, Stimulus, Live Components) | Pantallas reactivas sin un frontend aparte |
| Mensajería | Symfony Messenger | Buses de comandos, consultas y eventos; colas asíncronas en hitos posteriores |
| Calidad | PHPStan nivel 8, Deptrac, PHPUnit | Tipado estricto, fronteras de arquitectura y tests |

## Arquitectura

### Monolito modular

La aplicación es un solo despliegue, pero el código está dividido en **módulos** (contextos delimitados) independientes, cada uno con su propio modelo y responsabilidades. Así se mantiene la sencillez operativa de un monolito sin que el código se convierta en una sola pieza acoplada.

| Módulo | Responsabilidad | Estado |
|---|---|---|
| `src/IdentityAccess` | Usuarios, roles, departamentos y contexto de seguridad | Hito 1 |
| `src/AuditCompliance` | Registro inmutable de acciones | Hito 1 |
| `src/DocumentIngestion` | Lectura de fuentes (Drive, SharePoint, SMB), extracción y troceado | Hito 2 |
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
DocumentIngestion, KnowledgeRetrieval, AuditCompliance  →  IdentityAccess
ProposalGenerator                                       →  IdentityAccess, KnowledgeRetrieval
```

Por ejemplo, `AuditCompliance` no consulta las tablas de usuarios: escucha los eventos que publica `IdentityAccess` (`UserRegistered`, `UserDepartmentsReassigned`…) y los registra.

### Buses de mensajes

Toda operación pasa por uno de tres buses de Symfony Messenger, accesibles a través de interfaces propias de `Shared`:

| Bus | Interfaz | Uso |
|---|---|---|
| `command.bus` | `CommandBus` | Operaciones que cambian el estado. Cada comando se ejecuta dentro de una transacción de base de datos |
| `query.bus` | `QueryBus` | Lecturas. Devuelven vistas (DTO `readonly`), nunca entidades |
| `event.bus` | `EventBus` | Eventos de integración entre módulos |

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
# 1. Levantar los servicios (app, db, ollama, docling)
docker compose up -d --build

# 2. Instalar dependencias
docker compose exec app composer install

# 3. Secreto local: .env solo trae un valor de relleno
echo "APP_SECRET=$(openssl rand -hex 16)" > .env.local

# 4. Crear el esquema de la base de datos
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction

# 5. Crear el administrador inicial (pide los datos que falten; la contraseña, sin mostrarla)
docker compose exec app php bin/console kerno:identity:create-admin
```

Después:

- `http://localhost:8080/login`: inicio de sesión.
- `http://localhost:8080/admin`: administración de usuarios y departamentos (solo `ROLE_ADMIN`).
- `http://localhost:8080/cuenta`: contexto de seguridad del usuario conectado.
- `http://localhost:8080/health`: estado de PostgreSQL y Ollama en JSON.

En desarrollo, el worker de FrankenPHP se reinicia solo al cambiar `src/`, `config/`, `.env*` o `composer.lock` (ver [compose.override.yaml](compose.override.yaml)).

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

**Partes de la especificación aún sin implementar:**

- Comprobación de Docling y del estado de los workers de Messenger en `/health`.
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
| `tests/Integration` | Casos de uso, repositorios, seguridad, auditoría y consola, con el contenedor de Symfony y PostgreSQL |
| `tests/Functional` | Peticiones HTTP completas: login, administración, Live Components y criterios de aceptación |

Al cierre del Hito 1 había 237 tests, y PHPStan y Deptrac terminaban sin errores.

## Hoja de ruta

| Hito | Contenido |
|---|---|
| 0 | Cimientos, entorno reproducible y guardarraíles (hecho, con las partes pendientes indicadas arriba) |
| 1 | Identidad, departamentos, seguridad y auditoría (hecho) |
| 2 | [Pipeline de ingesta documental](docs/hitos/hito_2_pipeline_de_ingesta_documental.md) desde Google Drive o SharePoint |
| 3 | [Motor RAG seguro y chat con citas](docs/hitos/hito_3_motor_rag_seguro_y_chat_streaming_sse.md) en streaming |
| 4 | [Generador de presupuestos y propuestas](docs/hitos/hito_4_generador_de_presupuestos_y_propuestas.md) |
| 5 | [Adaptador SMB/NAS y empaquetado para instalar en cliente](docs/hitos/hito_5_adaptador_local_smb_y_empaquetado_appliance.md) |
| 6 | [Piloto interno, auditoría y endurecimiento](docs/hitos/hito_6_piloto_interno_auditor_a_y_endurecimiento.md) |

## Licencia

GNU GPL v3. Ver [LICENSE](LICENSE).
