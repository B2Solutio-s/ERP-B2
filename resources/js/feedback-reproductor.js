const velocidades = [1, 1.25, 1.5, 2];

const formatoTiempo = (segundos, total = false) => {
    if (!Number.isFinite(segundos) || segundos < 0) return '0:00';
    const completos = total ? Math.ceil(segundos) : Math.floor(segundos);
    const minutos = Math.floor(completos / 60);
    return `${minutos}:${String(completos % 60).padStart(2, '0')}`;
};

class ReproductorFeedback extends HTMLElement {
    connectedCallback() {
        queueMicrotask(() => {
            if (!this.isConnected || this.controlador) return;

            const audio = this.querySelector('audio');
            const reproducir = this.querySelector('[data-audio-reproducir]');
            const posicion = this.querySelector('[data-audio-posicion]');
            const onda = this.querySelector('[data-audio-onda]');
            const tiempo = this.querySelector('[data-audio-tiempo]');
            const velocidad = this.querySelector('[data-audio-velocidad]');
            const error = this.querySelector('[data-audio-error]');
            if (!audio || !reproducir || !posicion || !onda || !tiempo || !velocidad || !error) return;

            this.controlador = new AbortController();
            const { signal } = this.controlador;
            let duracionServidor = 0;
            onda.replaceChildren();
            const barras = Array.from({ length: 72 }, (_, indice) => {
                const barra = document.createElement('span');
                barra.style.height = `${3 + ((indice * 17 + indice * indice * 7) % 13)}px`;
                onda.append(barra);
                return barra;
            });

            const actualizar = () => {
                const duracion = duracionServidor || (Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : 0);
                const avance = duracion ? Math.min(audio.currentTime / duracion, 1) : 0;
                posicion.max = String(duracion);
                posicion.value = String(audio.currentTime || 0);
                posicion.disabled = !duracion;
                const transcurrido = formatoTiempo(audio.currentTime, audio.ended);
                const total = formatoTiempo(duracion, true);
                posicion.setAttribute('aria-valuetext', `${transcurrido} de ${total}`);
                tiempo.textContent = `${transcurrido} / ${total}`;
                barras.forEach((barra, indice) => barra.classList.toggle('feedback-audio-barra-activa', indice / barras.length < avance));
                this.classList.toggle('feedback-audio-sonando', !audio.paused);
                reproducir.setAttribute('aria-label', audio.paused ? 'Reproducir audio' : 'Pausar audio');
            };

            reproducir.addEventListener('click', async () => {
                if (audio.paused) {
                    try {
                        await audio.play();
                    } catch {
                        error.hidden = false;
                    }
                } else {
                    audio.pause();
                }
            }, { signal });
            posicion.addEventListener('input', () => {
                audio.currentTime = Number(posicion.value);
                actualizar();
            }, { signal });
            velocidad.addEventListener('click', () => {
                const siguiente = velocidades[(velocidades.indexOf(audio.playbackRate) + 1) % velocidades.length];
                audio.playbackRate = siguiente;
                velocidad.textContent = `x${String(siguiente).replace('.', ',')}`;
                velocidad.setAttribute('aria-label', `Velocidad de reproducción: ${String(siguiente).replace('.', ',')}×. Pulsar para cambiar`);
            }, { signal });
            for (const evento of ['loadedmetadata', 'durationchange', 'timeupdate', 'play', 'pause', 'ended']) {
                audio.addEventListener(evento, actualizar, { signal });
            }
            audio.addEventListener('loadedmetadata', () => {
                if (duracionServidor > 0 || (Number.isFinite(audio.duration) && audio.duration > 0)) error.hidden = true;
            }, { signal });
            audio.addEventListener('error', () => { error.hidden = false; }, { signal });
            actualizar();

            const urlDuracion = new URL(audio.src);
            urlDuracion.searchParams.set('duracion', '1');
            fetch(urlDuracion, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal })
                .then((respuesta) => {
                    if (!respuesta.ok) throw new Error('No se pudo calcular la duración del audio.');
                    return respuesta.json();
                })
                .then((datos) => {
                    const segundos = Number(datos?.duracion_segundos);
                    if (!(segundos > 0 && Number.isFinite(segundos))) throw new Error('No se pudo calcular la duración del audio.');
                    duracionServidor = segundos;
                    actualizar();
                })
                .catch((fallo) => {
                    if (fallo.name !== 'AbortError' && !(Number.isFinite(audio.duration) && audio.duration > 0)) {
                        error.textContent = 'No se pudo calcular la duración del audio.';
                        error.hidden = false;
                    }
                });
        });
    }

    disconnectedCallback() {
        this.querySelector('audio')?.pause();
        this.controlador?.abort();
        this.controlador = null;
    }
}

if (!customElements.get('reproductor-feedback')) {
    customElements.define('reproductor-feedback', ReproductorFeedback);
}
