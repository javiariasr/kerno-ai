# Hito 6: Piloto Interno, Auditoría y Endurecimiento para Cliente 1

## 1. Objetivo del Hito

Validar el producto en condiciones reales de trabajo diario dentro de tu propia empresa durante 2 a 3 semanas, detectar cuellos de botella de rendimiento o experiencia de usuario y cerrar el paquete comercial listo para instalar en el primer cliente externo.

## 2. Alcance y Entregables por Puntos

### Punto 2.1: Operación Real en Oficina (*Dogfooding*)

* Despliegue de la aplicación para uso diario por parte del personal de tu oficina con documentación real de proyectos, administración y comercial.
* Recogida estructurada de incidencias: consultas donde el sistema no encontró el documento esperado, tiempos de espera percibidos y sugerencias de plantillas de presupuestos.

### Punto 2.2: Calibración de Calidad RAG y Modelos

* Ajuste fino de parámetros basado en casos reales:
  * Calibración del tamaño de fragmentos (*chunk size*) y número de fragmentos inyectados en contexto (`top_k`).
  * Comparativa de rendimiento/calidad entre modelos cuantizados (ej. `qwen2.5:7b` vs `14b` o `32b`) para establecer los **perfiles recomendados de hardware** según tamaño de pyme (Perfil Oficina Pequeña 5-15 usuarios vs Perfil Pyme Mediana 15-50 usuarios).
  * Botón de valoración rápida (pulgar arriba / abajo con comentario opcional) en cada respuesta del chat para detectar fallos de recuperación sin comprometer la confidencialidad.

### Punto 2.3: Panel de Salud y Gobierno para el Administrador de la Pyme

* Vista ejecutiva en Symfony UX con indicadores claros:
  * Estado del sistema (servicios activos, espacio libre en disco, última sincronización de carpetas).
  * Estadísticas agregadas de uso por departamento (número de consultas, documentos indexados, presupuestos generados).
  * Visor filtrado del registro de auditoría (`AuditCompliance`) exportable para inspecciones internas o cumplimiento normativo.

### Punto 2.4: Documentación Operativa y Comercial

* **Manual de despliegue técnico:** Guía paso a paso para que cualquier miembro de tu equipo técnico instale y actualice un nodo cliente.
* **Guía rápida de usuario (1 página):** Manual visual para entregar a los empleados de la pyme el día de la puesta en marcha.

## 3. Criterios de Aceptación (Definition of Done)

1. Tras 2 semanas de uso continuo interno, el sistema mantiene una disponibilidad del 100 % y 0 incidentes de aislamiento entre departamentos.
2. Al menos el 80 % de las consultas de prueba sobre documentación interna devuelven una respuesta precisa con cita correcta a la primera.
3. Quedan definidos y documentados dos perfiles estándar de hardware (básico y avanzado) con sus tiempos de respuesta medidos, listos para presentar en ofertas comerciales a clientes.