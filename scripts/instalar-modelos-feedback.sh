#!/usr/bin/env bash
# Modelos locales de mayor precisión y detección de voz para feedback.
set -euo pipefail
umask 077

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DESTINO="$RAIZ/storage/app/private/feedback/motor"
mkdir -p "$DESTINO"
chmod 0750 "$DESTINO"
TEMPORAL="$(mktemp -d "$DESTINO/modelos.XXXXXX")"
trap 'rm -rf "$TEMPORAL"' EXIT

descargar_verificado() {
    local nombre="$1" url="$2" esperado="$3"
    local archivo="$DESTINO/$nombre"
    local actual=''

    if [[ -s "$archivo" ]]; then
        actual="$(sha256sum "$archivo" | cut -d ' ' -f 1)"
    fi
    if [[ "$actual" == "$esperado" ]]; then
        chmod 0640 "$archivo"
        return
    fi

    curl --fail --silent --show-error --location --retry 3 "$url" --output "$TEMPORAL/$nombre"
    actual="$(sha256sum "$TEMPORAL/$nombre" | cut -d ' ' -f 1)"
    [[ "$actual" == "$esperado" ]] || { echo "El modelo $nombre no pasó la verificación SHA-256." >&2; exit 1; }
    install -m 0640 "$TEMPORAL/$nombre" "$archivo"
}

descargar_verificado 'ggml-small.bin' \
    'https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-small.bin' \
    '1be3a9b2063867b937e64e2ec7483364a79917e157fa98c5d94b5c1fffea987b'

descargar_verificado 'ggml-silero-v6.2.0.bin' \
    'https://huggingface.co/ggml-org/whisper-vad/resolve/main/ggml-silero-v6.2.0.bin' \
    '2aa269b785eeb53a82983a20501ddf7c1d9c48e33ab63a41391ac6c9f7fb6987'

echo 'Modelos small y VAD verificados.'
