# Checklist de publicación v0.1.0

La primera publicación debe identificarse como pre-release hasta validar instalación y pruebas.

- [ ] Confirmar titularidad y autorización escrita para licenciar el código y sus dependencias.
- [ ] Revisar historial Git, configuraciones, colecciones Postman, identificadores personales y secretos; revocar credenciales expuestas si corresponde.
- [ ] Confirmar que la instalación se puede reproducir sin acceso a producción.
- [ ] Verificar sintaxis PHP y pruebas offline en GitHub Actions.
- [ ] Ejecutar pruebas de integración en un entorno aislado con datos ficticios.
- [ ] Añadir capturas de una instancia de demostración, sin datos personales.
- [ ] Actualizar CHANGELOG y crear tag v0.1.0 tras aprobar los puntos anteriores.
- [ ] Publicar en GitHub Releases como pre-release, indicando dependencias externas y limitaciones.

No desplegar automáticamente en Hostinger ni ejecutar cron de producción.

## Metadatos sugeridos

Descripción: REST API for workforce management, HR integration, attendance tracking and business process automation built with PHP and MySQL.

Topics: php, rest-api, mysql, hr-management, attendance-tracking, workforce-management, automation.

## Notas de publicación propuestas

Initial development preview of GrooFlow Backend: PHP REST API, MySQL persistence, workforce and attendance modules, Buk and Ctrlit integration pipelines, and offline backend checks. Requires a compatible local configuration; external integrations require authorized credentials. Not a production-certified release.
