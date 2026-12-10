# Hito 4: El Gancho Comercial — Generador de Presupuestos y Propuestas

## 1. Objetivo del Hito

Construir el primer flujo vertical de alto valor empresarial que transforme el conocimiento indexado en documentos listos para el negocio, permitiendo redactar presupuestos y propuestas comerciales coherentes con el histórico y tarifas vigentes de la empresa.

## 2. Alcance y Entregables por Puntos

### Punto 4.1: Gestión de Plantillas Corporativas (`ProposalGenerator`)

* **Configuración por departamento/empresa:**
  * Permitir subir una plantilla base en formato `.docx` con marcadores estándar (ej. `${cliente_nombre}`, `${fecha}`, `${alcance_proyecto}`, `${partidas_economicas}`, `${condiciones_generales}`).
  * Definir reglas de estilo y tono comercial (ej. formal técnico, cercano pyme, cláusulas legales obligatorias).

### Punto 4.2: Flujo Guiado de Creación de Presupuestos

* **Paso 1 — Entrada de requisitos:** Formulario en Symfony UX donde el comercial introduce nombre del cliente, sector, necesidades expresadas (o pega directamente el correo electrónico de solicitud del cliente) y selecciona la plantilla corporativa.
* **Paso 2 — Recuperación de antecedentes y tarifas (RAG Especializado):**
  * El sistema busca automáticamente dentro de los departamentos autorizados del usuario:
    1. Los 3 presupuestos anteriores más similares aprobados por la empresa.
    2. Las líneas de tarifas o precios unitarios vigentes en los Excel/PDF de precios.
* **Paso 3 — Generación y Edición Asistida:**
  * El LLM genera un borrador estructurado (JSON intermedio validado) con: introducción personalizada, alcance técnico, desglose de partidas/conceptos con precios referenciados a la tarifa vigente y plazos estimados.
  * El usuario puede revisar y editar cada bloque en pantalla o pedirle al asistente ajustes puntuales (*"Ajusta el plazo a 3 semanas e incluye mantenimiento mensual opcional"*).

### Punto 4.3: Exportación Profesional

* **Generación de entregables:**
  * Renderizado del documento final inyectando los datos aprobados en la plantilla corporativa `.docx` (usando `phpoffice/phpword`) y conversión opcional a `.pdf` listo para enviar al cliente.
  * Guardado del historial de presupuestos generados en la base de datos vinculado al usuario creador.

## 3. Criterios de Aceptación (Definition of Done)

1. Un usuario comercial pega un correo real de petición de oferta de un cliente y obtiene en menos de 60 segundos un borrador estructurado basado en presupuestos históricos y tarifas reales indexadas en el Hito 2.
2. El usuario puede editar manualmente cualquier partida o texto antes de exportar.
3. El archivo `.docx` descargado conserva el logotipo, tipografía y estructura de la plantilla corporativa sin errores de formato.