#!/usr/bin/env bash
# Graba las respuestas reales de docling-serve que usan los tests del
# adaptador de Docling. Usa la misma API asíncrona que el adaptador
# (convert/file/async -> status/poll -> result) y las mismas opciones.
#
# Uso: tests/Fixtures/Docling/record.sh [fixture…]
#   Sin argumentos graba todas; con nombres (pdf-texto, docx…) solo esas.
#   DOCLING_URL cambia el servicio (por defecto http://localhost:5001).
# Los documentos de source/ son sintéticos (sin datos reales de la empresa).
set -euo pipefail

DOCLING_URL="${DOCLING_URL:-http://localhost:5001}"
ONLY=("$@")
DIR="$(cd "$(dirname "$0")" && pwd)"

pretty() { python3 -I -m json.tool --indent 2 --no-ensure-ascii; }

record() {
    local source="$1" name="$2"
    local submit status task_id state

    if [[ ${#ONLY[@]} -gt 0 && ! " ${ONLY[*]} " =~ " ${name} " ]]; then
        return 0
    fi

    # include_images=false: las imágenes en base64 no sirven para el texto y
    # multiplican el tamaño de la respuesta.
    submit="$(curl -sS --fail-with-body -X POST "${DOCLING_URL}/v1/convert/file/async" \
        -F "files=@${DIR}/source/${source}" \
        --form-string 'to_formats=json' \
        --form-string 'do_ocr=true' \
        --form-string 'force_ocr=false' \
        --form-string 'do_pdf_heading_hierarchy=true' \
        --form-string 'include_images=false' \
        --form-string 'image_export_mode=placeholder' \
        --form-string 'abort_on_error=false')"
    printf '%s' "${submit}" | pretty > "${DIR}/${name}.submit.json"
    task_id="$(printf '%s' "${submit}" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["task_id"])')"

    # wait= devuelve en cuanto cambia el estado (pending -> started), no al
    # terminar: hay que esperar también entre consultas.
    state=''
    for _ in $(seq 1 120); do
        status="$(curl -sS --fail-with-body "${DOCLING_URL}/v1/status/poll/${task_id}?wait=5")"
        state="$(printf '%s' "${status}" | python3 -I -c 'import json,sys; print(json.load(sys.stdin)["task_status"])')"
        if [[ "${state}" == "success" || "${state}" == "failure" || "${state}" == "partial_success" ]]; then
            break
        fi
        sleep 2
    done
    printf '%s' "${status}" | pretty > "${DIR}/${name}.status.json"
    if [[ "${state}" != "success" && "${state}" != "failure" && "${state}" != "partial_success" ]]; then
        echo "${name}: sin terminar (${state})" >&2
        return 1
    fi

    curl -sS --fail-with-body "${DOCLING_URL}/v1/result/${task_id}" | pretty > "${DIR}/${name}.result.json"
    echo "${name}: ${state}"
}

record propuesta-texto.pdf pdf-texto
record procedimiento-escaneado.pdf pdf-escaneado
record procedimiento.docx docx
record tarifas.xlsx xlsx
record presentacion.pptx pptx
