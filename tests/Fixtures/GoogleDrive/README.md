# Respuestas de la API de Google Drive v3

Construidas a partir de la documentación pública (no grabadas contra una
cuenta real): files.get, files.list, el canje de token OAuth 2.0 de una
cuenta de servicio y los errores estándar de la API. Los ids son ficticios.

- `token.json`: respuesta de `POST https://oauth2.googleapis.com/token`.
- `folder.json`: files.get de la carpeta raíz en "Mi unidad".
- `files_page1.json`, `files_page2.json`: files.list paginado de la raíz.
  La página 1 incluye una subcarpeta, un acceso directo, un Documento de
  Google, una Hoja, un formulario y un PDF; la página 2, un DOCX y un XLSX.
- `subfolder_page.json`: files.list de la subcarpeta.
- `shared_drive_folder.json`: files.get de una carpeta en una unidad compartida.
- `errors/*.json`: cuerpos de error de Drive y de OAuth.
