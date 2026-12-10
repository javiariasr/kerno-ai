# Hito 0: Cimientos, Entorno Reproducible y Guardarraíles de Arquitectura

## 1. Objetivo del Hito
Establecer la base tecnológica, la infraestructura contenerizada y las reglas estrictas de arquitectura de software sobre las que se construirá toda la aplicación. El propósito es garantizar que cualquier desarrollador (o asistente de código como Antigravity) trabaje sobre un entorno idéntico y bajo normas automatizadas que impidan el acoplamiento entre módulos y aseguren el aislamiento de datos desde el primer día.

---

## 2. Alcance y Entregables por Puntos

### Punto 2.1: Infraestructura Contenerizada (`compose.yaml`)
Definir e implementar la orquestación de servicios mediante Docker Compose para disponer de todo el ecosistema en local con un único comando (`docker compose up -d`).

* **Servicios obligatorios:**
  * **`app` (FrankenPHP + PHP 8.4):** Servidor de aplicaciones configurado en **modo Worker** para mantener Symfony en memoria y soportar respuestas en tiempo real (SSE). Debe incluir las extensiones `pdo_pgsql`, `intl`, `zip`, `opcache` y `sockets`.
  * **`database` (PostgreSQL 17 + `pgvector`):** Base de datos principal encargada de almacenar tanto las tablas relacionales de negocio como los vectores de búsqueda semántica. Volumen persistente obligatorio.
  * **`llm_engine` (Ollama):** Motor de inferencia local para ejecutar modelos de lenguaje y generación de *embeddings*. Volumen persistente para no redescargar los modelos al reiniciar contenedores, con soporte opcional preparado para GPU NVIDIA.
  * **`document_parser` (Docling / Apache Tika):** Microservicio interno dedicado exclusivamente a recibir archivos (PDF, DOCX, XLSX) vía HTTP local y devolver su contenido estructurado en texto/Markdown.
* **Requisitos de red:**
  * Todos los servicios deben comunicarse a través de una red interna privada (`ai_internal_net`).
  * Únicamente el servidor web (`app`) expondrá puertos hacia la red del host/oficina (`80` / `443`). El motor de IA y la base de datos nunca serán accesibles directamente desde el exterior.

---

### Punto 2.2: Inicialización de Symfony 8.2 y Configuración Base
Crear el proyecto base de Symfony siguiendo las mejores prácticas de configuración para entornos corporativos.

* **Tareas específicas:**
  * Inicializar proyecto base con **Symfony 8.2** (skeleton web/webapp limpio).
  * Configurar variables de entorno tipadas en `.env` (con plantilla `.env.example` documentada) para las URLs internas de Ollama (`OLLAMA_BASE_URL`), Docling (`PARSER_BASE_URL`) y conexión a PostgreSQL (`DATABASE_URL`).
  * Instalar y habilitar el ecosistema **Symfony UX** (Turbo + Stimulus) para construir interfaces reactivas sin necesidad de mantener un frontend separado.
  * Configurar **Symfony Messenger** utilizando Doctrine (PostgreSQL) como transporte por defecto para las futuras colas de procesamiento documental asíncrono.

---

### Punto 2.3: Estructura de Monolito Modular y Arquitectura Hexagonal
Organizar el directorio `src/` abandonando la estructura tradicional por tipo de archivo (`Controller/`, `Entity/`) en favor de **Contextos Delimitados (Módulos de Negocio)**.

* **Módulos iniciales a crear en `src/`:**
  1. `Shared`: Clases transversales muy acotadas (ej. `Uuid`, excepciones base, buses de comandos/consultas).
  2. `IdentityAccess`: Gestión de usuarios, departamentos y contexto de seguridad.
  3. `DocumentIngestion`: Conectores de origen de archivos, extracción de texto y troceado.
  4. `KnowledgeRetrieval`: Almacenamiento vectorial, búsqueda híbrida y comunicación con el LLM.
  5. `ProposalGenerator`: Casos de uso de negocio (generación de presupuestos y plantillas).
  6. `AuditCompliance`: Registro inmutable de acciones, consultas y accesos.
* **Subestructura interna obligatoria dentro de cada módulo:**
  * `Domain/`: Entidades puras, *Value Objects*, Eventos de Dominio e Interfaces (Puertos). **Prohibido importar clases de Symfony, Doctrine o librerías externas.**
  * `Application/`: Casos de uso (Comandos y Consultas), DTOs de entrada/salida y Manejadores (*Handlers*).
  * `Infrastructure/`: Implementaciones concretas (Adaptadores de repositorio Doctrine, clientes HTTP para Ollama/Docling, Controladores HTTP, Comandos de consola).

---

### Punto 2.4: Guardarraíles Automatizados de Calidad y Arquitectura
Configurar herramientas de análisis estático que actúen como "policía arquitectónico" para evitar degradación del código durante el desarrollo asistido por IA.

* **Deptrac (Control de Fronteras):**
  * Crear el archivo `deptrac.yaml` definiendo las capas (`Domain`, `Application`, `Infrastructure`) y los módulos.
  * Regla 1: `Domain` no puede depender de `Application` ni de `Infrastructure`.
  * Regla 2: `Application` solo puede depender de `Domain`.
  * Regla 3: Un módulo (ej. `KnowledgeRetrieval`) no puede acceder directamente a las clases internas de otro módulo; solo puede comunicarse mediante eventos o interfaces públicas definidas en `Domain`.
* **PHPStan (Tipado Estricto):**
  * Configurar `phpstan.neon` en **Nivel 8** (máximo rigor de tipos) con la extensión oficial de Symfony y Doctrine.
* **PHP-CS-Fixer / Pint:**
  * Definir estándar de formato de código PSR-12 / PER-CS2.0 para mantener consistencia visual.
* **Reglas de Contexto para Antigravity:**
  * Crear en la raíz del proyecto el archivo de instrucciones de arquitectura para que el asistente de desarrollo conozca siempre los módulos, la prohibición de dependencias en `Domain` y la obligación de filtrar por departamento en cualquier consulta de datos.

---

### Punto 2.5: Panel de Diagnóstico y Endpoint de Salud (`/health`)
Construir la primera pieza funcional de verificación del sistema para validar que todas las piezas de infraestructura se ven entre sí correctamente.

* **Funcionalidades:**
  * Endpoint JSON `GET /health` (y una vista básica de estado para administradores) que compruebe en tiempo real:
    1. Conexión activa con **PostgreSQL** y verificación de que la extensión `vector` (`pgvector`) está instalada y operativa.
    2. Conexión activa con el contenedor de **Ollama** y listado de modelos descargados actualmente en local.
    3. Conexión activa con el servicio de extracción documental (**Docling/Tika**).
    4. Estado de los *workers* de **Symfony Messenger**.
  * Comando de consola `php bin/console app:system:init` que ejecute las migraciones iniciales, cree la extensión `vector` en PostgreSQL si no existe y descargue en Ollama un modelo base ligero de pruebas (ej. `qwen2.5:7b` y un modelo de *embeddings* como `nomic-embed-text` o `bge-m3`).

---

## 3. Criterios de Aceptación (Definition of Done)
El Hito 0 se considerará completado y listo para pasar al Hito 1 cuando se cumplan todas estas condiciones:

1. **Arranque limpio:** Clonando el repositorio en una máquina nueva con Docker instalado, ejecutar `docker compose up -d` levanta los 4 servicios sin errores en menos de 2 minutos.
2. **Validación de IA local:** Al acceder a `/health`, el sistema responde `HTTP 200` confirmando conexión con PostgreSQL (`pgvector` activo), Ollama (con al menos un modelo de chat y uno de *embeddings* operativos) y el extractor documental.
3. **Arquitectura blindada:** Al ejecutar `vendor/bin/deptrac` y `vendor/bin/phpstan analyse`, ambos comandos finalizan con **0 errores**.
4. **Prueba de violación arquitectónica:** Si se introduce intencionadamente una dependencia de `Infrastructure` dentro de `Domain`, Deptrac bloquea la validación reportando la infracción.