# Hito 5: Adaptador de Red Local (SMB/NAS) y Empaquetado *Appliance*

## 1. Objetivo del Hito

Desacoplar el sistema de internet y de proveedores cloud, habilitando la conexión directa a servidores de archivos locales de pymes (Windows Server / NAS) y empaquetando la instalación para que el equipo técnico pueda desplegarla en casa del cliente de forma rápida y repetible.

## 2. Alcance y Entregables por Puntos

### Punto 2.1: Adaptador de Carpetas Locales y Red (SMB/CIFS)

* **Implementación en `DocumentIngestion\Infrastructure`:**
  * Nuevo adaptador `LocalFilesystemDocumentSource` que implementa `DocumentSourceInterface` sobre volúmenes montados localmente o recursos compartidos SMB/NFS de la red de la oficina.
  * Reutilización íntegra del pipeline de extracción (Docling), troceado y seguridad del Hito 2 sin modificar el dominio.

### Punto 2.2: Adaptador Opcional de Directorio Corporativo (LDAP / Active Directory)

* **Implementación en `IdentityAccess\Infrastructure`:**
  * Integración con el componente `symfony/ldap` para clientes que dispongan de controlador de dominio Windows.
  * Mapeo configurable entre grupos de seguridad de Active Directory (`CN=Comercial,OU=Grupos...`) y los `Department` internos de la aplicación, conviviendo con el modo manual para pymes sin dominio.

### Punto 2.3: Automatización de Despliegue y Operación Remota

* **Script de aprovisionamiento (`install.sh` / Ansible Playbook):**
  * Automatiza sobre una instalación limpia de Ubuntu Server / Debian: instalación de Docker, configuración de firewall local, generación de certificados TLS autofirmados para dominio interno (`https://ia.oficina.local`), levantamiento de contenedores y descarga de modelos Ollama predefinidos.
* **Canal seguro de mantenimiento (Sin acceso a datos de negocio):**
  * Configuración opcional de túnel VPN ligero (WireGuard/Tailscale) exclusivo para que tu equipo técnico pueda desplegar actualizaciones de la imagen Docker de Symfony y monitorizar métricas de hardware (uso de disco, RAM, temperatura de GPU) sin tener acceso a los documentos ni chats del cliente.

## 3. Criterios de Aceptación (Definition of Done)

1. Se despliega la aplicación desde cero en una máquina limpia conectada a una carpeta compartida de red local mediante el script automatizado en menos de 30 minutos.
2. Desconectando el cable de internet del servidor de pruebas, el inicio de sesión, la búsqueda documental en el chat y la generación de presupuestos siguen funcionando al 100 %.
3. En un entorno de prueba con servidor LDAP/AD, al añadir un usuario a un grupo en el directorio, este hereda automáticamente el acceso a su departamento en la aplicación.