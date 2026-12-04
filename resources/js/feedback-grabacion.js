const sala = document.querySelector('[data-feedback-sala]');

if (sala) {
    const consentimiento = sala.querySelector('[data-consentimiento]');
    const iniciar = sala.querySelector('[data-iniciar]');
    const detener = sala.querySelector('[data-detener]');
    const reintentar = sala.querySelector('[data-reintentar]');
    const estado = sala.querySelector('[data-estado]');
    const tiempo = sala.querySelector('[data-tiempo]');
    const limite = 90 * 1024 * 1024;
    let grabador = null;
    let flujo = null;
    let partes = [];
    let audio = null;
    let reloj = null;
    let inicio = 0;
    let guardado = false;

    const mostrar = (mensaje, error = false) => {
        estado.textContent = mensaje;
        estado.classList.toggle('text-rose-700', error);
        estado.classList.toggle('text-slate-600', !error);
    };

    const formatoTiempo = (segundos) => `${String(Math.floor(segundos / 60)).padStart(2, '0')}:${String(segundos % 60).padStart(2, '0')}`;

    const enviar = async () => {
        if (!audio) return;

        mostrar('Enviando y guardando la grabación…');
        reintentar.hidden = true;
        detener.disabled = true;
        const tipo = audio.type.includes('mp4') ? 'm4a' : audio.type.includes('ogg') ? 'ogg' : 'webm';
        const datos = new FormData();
        datos.append('consentimiento', '1');
        datos.append('audio', audio, `feedback.${tipo}`);

        try {
            const respuesta = await fetch(sala.dataset.urlSubida, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
                body: datos,
            });
            const resultado = await respuesta.json();
            if (!respuesta.ok || !resultado.ok) {
                throw new Error(Object.values(resultado.errors || {})[0]?.[0] || resultado.message || 'No se pudo guardar el audio.');
            }
            guardado = true;
            audio = null;
            mostrar('Grabación guardada correctamente.');
            window.setTimeout(() => window.location.reload(), 900);
        } catch (error) {
            mostrar(error.message || 'Falló el envío. Revisa la conexión y vuelve a intentarlo.', true);
            reintentar.hidden = false;
        }
    };

    iniciar?.addEventListener('click', async () => {
        if (!consentimiento.checked) {
            mostrar('Confirma el consentimiento de ambas personas antes de grabar.', true);
            return;
        }
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            mostrar('Este navegador necesita una conexión HTTPS y permiso de micrófono para grabar.', true);
            return;
        }

        try {
            flujo = await navigator.mediaDevices.getUserMedia({ audio: true });
            const tipo = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg'].find((opcion) => MediaRecorder.isTypeSupported(opcion));
            grabador = new MediaRecorder(flujo, tipo ? { mimeType: tipo } : undefined);
            partes = [];
            audio = null;
            grabador.addEventListener('dataavailable', (evento) => {
                if (evento.data.size) partes.push(evento.data);
            });
            grabador.addEventListener('stop', () => {
                flujo.getTracks().forEach((pista) => pista.stop());
                window.clearInterval(reloj);
                audio = new Blob(partes, { type: grabador.mimeType || 'audio/webm' });
                partes = [];
                if (audio.size > limite) {
                    mostrar('El audio superó 90 MB y no puede enviarse. Inicia una grabación más corta.', true);
                    audio = null;
                    iniciar.disabled = false;
                    return;
                }
                enviar();
            }, { once: true });
            grabador.start(1000);
            inicio = Date.now();
            reloj = window.setInterval(() => {
                tiempo.textContent = formatoTiempo(Math.floor((Date.now() - inicio) / 1000));
            }, 1000);
            iniciar.disabled = true;
            detener.disabled = false;
            mostrar('Grabando…');
        } catch (error) {
            flujo?.getTracks().forEach((pista) => pista.stop());
            mostrar('No se pudo activar el micrófono. Revisa el permiso del navegador.', true);
        }
    });

    detener?.addEventListener('click', () => {
        if (grabador?.state === 'recording') {
            detener.disabled = true;
            grabador.stop();
            mostrar('Preparando el audio para enviarlo…');
        }
    });

    reintentar?.addEventListener('click', enviar);
    window.addEventListener('beforeunload', (evento) => {
        if (!guardado && (grabador?.state === 'recording' || audio)) {
            evento.preventDefault();
        }
    });
}
