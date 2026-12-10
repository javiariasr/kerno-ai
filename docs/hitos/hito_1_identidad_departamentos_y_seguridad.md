# Hito 1: Identidad, Departamentos y Aislamiento de Seguridad

## 1. Objetivo del Hito

Construir el núcleo de seguridad y control de acceso del sistema antes de ingestar ningún documento. Se busca garantizar que la estructura organizativa de la empresa (departamentos y niveles de acceso) gobierne de forma estricta e ineludible cualquier operación posterior de lectura, indexación o consulta a la IA.

## 2. Alcance y Entregables por Puntos

### Punto 2.1: Modelo de Dominio de Identidad y Estructura Organizativa (`IdentityAccess\Domain`)

* **Entidades y Value Objects:**
  * `Department`: Representa un área funcional de la empresa (ej. *Dirección, Comercial, Administración, Operaciones*). Incluye `DepartmentId` (UUID), nombre, código único y estado activo/inactivo.
  * `User`: Representa a un empleado. Incluye `UserId`, email corporativo, nombre completo, rol de sistema (`ROLE_ADMIN`, `ROLE_MANAGER`, `ROLE_USER`) y la colección de `DepartmentId` a los que pertenece (un usuario puede pertenecer a uno o varios departamentos).
  * `SecurityContext` (Inmutable): Objeto de valor que encapsula la identidad del usuario actual, sus roles y la lista cerrada de `DepartmentId` autorizados. **Este objeto será parámetro obligatorio en todos los casos de uso de búsqueda y generación.**
* **Puertos (Interfaces):**
  * `IdentityProviderInterface`: Contrato que abstrae el origen de los usuarios y grupos, permitiendo gestionar usuarios localmente hoy e integrar LDAP/Active Directory o OIDC en el Hito 5 sin alterar el dominio.

### Punto 2.2: Gestión Manual de Usuarios y Departamentos (`Application` e `Infrastructure`)

* **Casos de uso:**
  * Crear, editar y desactivar departamentos.
  * Dar de alta usuarios manualmente con contraseña local segura, asignar roles y vincularlos a uno o más departamentos.
  * Permitir que un `ROLE_ADMIN` reasigne departamentos a un usuario con efecto inmediato en sus siguientes consultas.
* **Interfaz de Administración (Symfony UX):**
  * Pantallas limpias basadas en Twig + Live Components para gestionar el organigrama de usuarios y departamentos sin depender de consola ni SQL.

### Punto 2.3: Seguridad Transversal y Voters de Symfony

* **Autenticación y Sesión:**
  * Formulario de inicio de sesión estándar de Symfony Security con protección CSRF y bloqueo temporal ante intentos fallidos reiterados.
  * Servicio `CurrentSecurityContextProvider` que construye el `SecurityContext` del usuario logueado en cada petición HTTP o mensaje de consola.
* **Voters de Autorización:**
  * Implementar `DepartmentAccessVoter` para validar permisos antes de visualizar recursos o ejecutar acciones vinculadas a un departamento.

### Punto 2.4: Módulo Base de Auditoría Inmutable (`AuditCompliance`)

* **Diseño del registro:**
  * Entidad `AuditLog` de solo inserción (`INSERT` permitido; `UPDATE` y `DELETE` bloqueados a nivel de aplicación y permisos de base de datos).
  * Campos mínimos: `event_id`, `timestamp_utc`, `user_id`, `user_email`, `department_ids_snapshot`, `action_type` (ej. `LOGIN`, `DEPARTMENT_ASSIGNED`, `DOCUMENT_ACCESSED`), `resource_id` y `metadata_json`.
* **Integración automática:**
  * Suscriptor de eventos de Symfony que registre automáticamente inicios de sesión y cambios de permisos sobre usuarios y departamentos.

## 3. Criterios de Aceptación (Definition of Done)

1. Un administrador puede crear 3 departamentos (*Dirección*, *Comercial*, *Taller*) y 2 usuarios asignados a departamentos distintos desde la interfaz web.
2. En cada petición autenticada, la aplicación resuelve correctamente el `SecurityContext` inmutable del usuario.
3. Cualquier cambio de asignación de departamento queda registrado de forma inmutable en la tabla `audit_logs`.
4. Tests funcionales automatizados verifican que un usuario sin rol `ROLE_ADMIN` recibe `HTTP 403` al intentar acceder a la gestión de departamentos o usuarios.