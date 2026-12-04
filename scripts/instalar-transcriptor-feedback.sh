#!/usr/bin/env bash
# Instala whisper.cpp y el modelo multilingüe en storage privado, sin root.
set -euo pipefail
umask 077

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DESTINO="$RAIZ/storage/app/private/feedback/motor"
TEMPORALES="$RAIZ/storage/app/private/feedback/temporal"
MODELO_SHA256="60ed5bc3dd14eea856493d334349b405782ddcaf0028d4b5df4088345fba2efe"

mkdir -p "$DESTINO" "$TEMPORALES"
# Web y cola usan UID distintos, pero comparten el grupo del volumen.
chmod 0750 "$DESTINO"
chmod 0770 "$TEMPORALES"

if [[ -x "$DESTINO/whisper-cli" && -s "$DESTINO/ggml-base.bin" ]]; then
    chmod 0750 "$DESTINO/whisper-cli"
    chmod 0640 "$DESTINO/ggml-base.bin"
    ACTUAL_SHA256="$(sha256sum "$DESTINO/ggml-base.bin" | cut -d ' ' -f 1)"
    if [[ "$ACTUAL_SHA256" == "$MODELO_SHA256" ]]; then
        echo 'El motor local de feedback ya está instalado.'
        bash "$RAIZ/scripts/instalar-modelos-feedback.sh"
        bash "$RAIZ/scripts/instalar-diarizador-feedback.sh"
        exit 0
    fi
fi

TEMPORAL="$(mktemp -d "$DESTINO/instalacion.XXXXXX")"
trap 'rm -rf "$TEMPORAL"' EXIT

curl --fail --silent --show-error --location --retry 3 \
    'https://github.com/Kitware/CMake/releases/download/v3.31.10/cmake-3.31.10-linux-x86_64.tar.gz' \
    --output "$TEMPORAL/cmake.tar.gz"
mkdir "$TEMPORAL/cmake"
tar -xzf "$TEMPORAL/cmake.tar.gz" -C "$TEMPORAL/cmake" --strip-components=1

git clone --quiet --depth 1 --branch v1.9.6 \
    'https://github.com/ggml-org/whisper.cpp.git' "$TEMPORAL/whisper"
REVISION="$(git -C "$TEMPORAL/whisper" rev-parse HEAD)"
[[ "$REVISION" == 96ec4d9* ]] || { echo 'La versión descargada de whisper.cpp no coincide con la esperada.' >&2; exit 1; }

"$TEMPORAL/cmake/bin/cmake" -S "$TEMPORAL/whisper" -B "$TEMPORAL/compilacion" \
    -DCMAKE_BUILD_TYPE=Release -DBUILD_SHARED_LIBS=OFF -DWHISPER_BUILD_TESTS=OFF
"$TEMPORAL/cmake/bin/cmake" --build "$TEMPORAL/compilacion" --target whisper-cli -j 2

curl --fail --silent --show-error --location --retry 3 \
    'https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-base.bin' \
    --output "$TEMPORAL/ggml-base.bin"
ACTUAL_SHA256="$(sha256sum "$TEMPORAL/ggml-base.bin" | cut -d ' ' -f 1)"
[[ "$ACTUAL_SHA256" == "$MODELO_SHA256" ]] || { echo 'El modelo descargado no pasó la verificación SHA-256.' >&2; exit 1; }

install -m 0750 "$TEMPORAL/compilacion/bin/whisper-cli" "$DESTINO/whisper-cli"
install -m 0640 "$TEMPORAL/ggml-base.bin" "$DESTINO/ggml-base.bin"
echo 'Motor local de transcripción instalado correctamente.'
bash "$RAIZ/scripts/instalar-modelos-feedback.sh"
bash "$RAIZ/scripts/instalar-diarizador-feedback.sh"
