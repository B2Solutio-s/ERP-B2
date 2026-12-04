#!/usr/bin/env bash
# Instala sherpa-onnx y los modelos de voces en storage privado, sin root.
set -euo pipefail
umask 077

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DESTINO="$RAIZ/storage/app/private/feedback/motor/sherpa-onnx"
mkdir -p "$RAIZ/storage/app/private/feedback/motor"
BINARIO_SHA='3156ef63fd006ac0d91dab844f3896869f155665a3d25bcba5db6e8922357b67'
SEGMENTACION_SHA='220ad67ca923bef2fa91f2390c786097bf305bceb5e261d4af67b38e938e1079'
VOCES_SHA='f1ee61be04000b50392a63442e5dd9feaea7e81dddd494d3647cf1c3d88a1498'

hash_coincide() {
    [[ -f "$1" && "$(sha256sum "$1" | cut -d ' ' -f 1)" == "$2" ]]
}

if hash_coincide "$DESTINO/bin/sherpa-onnx-offline-speaker-diarization" "$BINARIO_SHA" \
    && hash_coincide "$DESTINO/model.onnx" "$SEGMENTACION_SHA" \
    && hash_coincide "$DESTINO/embeddings.onnx" "$VOCES_SHA" \
    && [[ -r "$DESTINO/lib/libonnxruntime.so" ]]; then
    echo 'El detector local de voces ya está instalado.'
    exit 0
fi

if [[ -e "$DESTINO" ]]; then
    echo 'La instalación de voces existente no coincide con los hashes esperados.' >&2
    exit 1
fi

TEMPORAL="$(mktemp -d "$RAIZ/storage/app/private/feedback/motor/diarizador.XXXXXX")"
trap 'rm -rf "$TEMPORAL"' EXIT

descargar() {
    curl --fail --silent --show-error --location --retry 3 "$1" --output "$2"
    hash_coincide "$2" "$3" || { echo 'Falló la verificación SHA-256 del detector de voces.' >&2; exit 1; }
}

descargar \
    'https://github.com/k2-fsa/sherpa-onnx/releases/download/v2.0.3/sherpa-onnx-v2.0.3-linux-x64-shared-no-tts.tar.bz2' \
    "$TEMPORAL/binario.tar.bz2" \
    'c16987540bc90cd10bab271023b2dcfb0864892b5af74cb1c9a9c7f1c4efe3af'
descargar \
    'https://github.com/k2-fsa/sherpa-onnx/releases/download/speaker-segmentation-models/sherpa-onnx-pyannote-segmentation-3-0.tar.bz2' \
    "$TEMPORAL/segmentacion.tar.bz2" \
    '24615ee884c897d9d2ba09bb4d30da6bb1b15e685065962db5b02e76e4996488'
descargar \
    'https://github.com/k2-fsa/sherpa-onnx/releases/download/speaker-recongition-models/3dspeaker_speech_eres2net_base_sv_zh-cn_3dspeaker_16k.onnx' \
    "$TEMPORAL/embeddings.onnx" "$VOCES_SHA"

tar xjf "$TEMPORAL/binario.tar.bz2" -C "$TEMPORAL"
tar xjf "$TEMPORAL/segmentacion.tar.bz2" -C "$TEMPORAL"
PAQUETE="$TEMPORAL/sherpa-onnx-v2.0.3-linux-x64-shared-no-tts"
MODELO="$TEMPORAL/sherpa-onnx-pyannote-segmentation-3-0"
hash_coincide "$PAQUETE/bin/sherpa-onnx-offline-speaker-diarization" "$BINARIO_SHA"
hash_coincide "$MODELO/model.onnx" "$SEGMENTACION_SHA"

mkdir -p "$TEMPORAL/instalado/bin" "$TEMPORAL/instalado/lib"
install -m 0750 "$PAQUETE/bin/sherpa-onnx-offline-speaker-diarization" "$TEMPORAL/instalado/bin/"
cp -a "$PAQUETE/lib/." "$TEMPORAL/instalado/lib/"
install -m 0640 "$MODELO/model.onnx" "$TEMPORAL/instalado/model.onnx"
install -m 0640 "$TEMPORAL/embeddings.onnx" "$TEMPORAL/instalado/embeddings.onnx"
install -m 0640 "$MODELO/LICENSE" "$TEMPORAL/instalado/LICENSE-segmentacion"
find "$TEMPORAL/instalado" -type d -exec chmod 0750 {} +
find "$TEMPORAL/instalado/lib" -type f -exec chmod 0640 {} +
mv "$TEMPORAL/instalado" "$DESTINO"

echo 'Detector local de dos voces instalado y verificado.'
