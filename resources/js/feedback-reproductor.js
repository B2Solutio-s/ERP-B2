const velocidades = [1, 1.25, 1.5, 2];

const formatoTiempo = (segundos) => {
    if (!Number.isFinite(segundos) || segundos < 0) return '0:00';
    const minutos = Math.floor(segundos / 60);
    return `${minutos}:${String(Math.floor(segundos % 60)).padStart(2, '0')}`;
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
            onda.replaceChildren();
            const barras = Array.from({ length: 72 }, (_, indice) => {
                const barra = document.createElement('span');
                barra.style.height = `${3 + ((indice * 17 + indice * indice * 7) % 13)}px`;
                onda.append(barra);
                return barra;
            });

            const actualizar = () => {
                const duracion = Number.isFinite(audio.duration) ? audio.duration : 0;
                const avance = duracion ? Math.min(audio.currentTime / duracion, 1) : 0;
                posicion.max = String(duracion);
                posicion.value = String(audio.currentTime || 0);
                posicion.disabled = !duracion;
                posicion.setAttribute('aria-valuetext', `${formatoTiempo(audio.currentTime)} de ${formatoTiempo(duracion)}`);
                tiempo.textContent = `${formatoTiempo(audio.currentTime)} / ${formatoTiempo(duracion)}`;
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
            audio.addEventListener('loadedmetadata', () => { error.hidden = true; }, { signal });
            audio.addEventListener('error', () => { error.hidden = false; }, { signal });
            actualizar();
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
