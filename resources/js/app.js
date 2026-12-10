import './signature-pad.js';
import './feedback-reproductor.js';

// Menú lateral desplegable: alterna la clase en <html> y recuerda la elección (el script del layout la aplica antes de pintar).
document.addEventListener('click', (evento) => {
    if (! evento.target.closest('[data-sidebar-toggle]')) {
        return;
    }

    const colapsado = document.documentElement.classList.toggle('sidebar-collapsed');

    try {
        localStorage.setItem('sidebar-collapsed', colapsado ? '1' : '0');
    } catch (e) {
        // sin almacenamiento: el estado solo dura la visita
    }
});

/**
 * Echo exposes an expressive API for subscribing to channels and listening
 * for events that are broadcast by Laravel. Echo and event broadcasting
 * allow your team to quickly build robust real-time web applications.
 */

import './echo';

// Comentarios de la asistencia diaria: se guardan al dejar de escribir y NO dependen de que Livewire vuelva a pintar la página
// (los refrescos por marcaciones en vivo borraban el texto que se estaba escribiendo). Las cajas llevan wire:ignore.
const temporizadoresComentario = new WeakMap();

const cajaComentario = (elemento) => elemento?.closest?.('[data-comentario-asistencia], [data-comentario-dia]') ?? null;

// El estado se muestra junto a la caja con un texto corto; el detalle de un error va en el tooltip.
const mostrarEstadoComentario = (caja, texto, clases, detalle = '') => {
    const contenedor = caja.closest('[data-comentario-asistencia], [data-comentario-dia]')?.parentElement;
    const estado = contenedor?.querySelector('[data-comentario-estado]');
    if (!estado) return;
    estado.textContent = texto;
    estado.title = detalle;
    estado.className = `${estado.className.replace(/text-(emerald|rose|slate)-\d+/g, '').trim()} ${clases}`;
};

const guardarComentarioAsistencia = async (caja) => {
    temporizadoresComentario.delete(caja);

    const raiz = caja.closest('[wire\\:id]');
    const componente = raiz && window.Livewire?.find(raiz.getAttribute('wire:id'));
    if (!componente) return;

    mostrarEstadoComentario(caja, 'Guardando…', 'text-slate-400');

    try {
        const resultado = 'comentarioDia' in caja.dataset
            ? await componente.guardarComentarioDia(caja.dataset.comentarioDia, caja.value)
            : await componente.guardarComentario(caja.dataset.fecha, caja.dataset.comentarioAsistencia, caja.value);

        resultado?.ok
            ? mostrarEstadoComentario(caja, '✓ Guardado', 'text-emerald-600')
            : mostrarEstadoComentario(caja, '✕ No se guardó', 'text-rose-600', resultado?.mensaje || 'No se pudo guardar el comentario.');
    } catch (error) {
        mostrarEstadoComentario(caja, '✕ No se guardó', 'text-rose-600', 'Revisa tu conexión e inténtalo de nuevo.');
    }
};

document.addEventListener('input', (evento) => {
    const caja = cajaComentario(evento.target);
    if (!caja) return;

    clearTimeout(temporizadoresComentario.get(caja));
    mostrarEstadoComentario(caja, '', 'text-slate-400');
    temporizadoresComentario.set(caja, setTimeout(() => guardarComentarioAsistencia(caja), 700));
});

// Al salir de la caja se guarda de inmediato lo que quedara pendiente.
document.addEventListener('focusout', (evento) => {
    const caja = cajaComentario(evento.target);
    if (!caja || !temporizadoresComentario.has(caja)) return;

    clearTimeout(temporizadoresComentario.get(caja));
    guardarComentarioAsistencia(caja);
});


// Un módulo puede abrir «Datos de…» (Registro de ingresos) en un iframe; al cerrarlo avisa a la página que lo contiene.
window.addEventListener('message', (evento) => {
    if (evento.origin !== window.location.origin || evento.data?.tipo !== 'cerrar-datos-embebidos') {
        return;
    }

    window.Livewire?.dispatch('cerrar-datos-embebidos');
});


/*
 * Matriz de asistencia mensual: la tabla mantiene su alto completo; la fila de días acompaña el desplazamiento de la
 * página y una barra horizontal queda al pie de la pantalla. Solo se activa en esa pantalla ([data-matriz-asistencia]).
 *
 * Rendimiento: se mueve solo <thead> (transform). Una variable CSS en un contenedor obligaría a recalcular los
 * estilos de las ~1000 celdas en cada paso del desplazamiento.
 */
const iniciarMatrizAsistencia = (raiz) => {
    // Los filtros quedan fijos desde el ancho «md»; mismo corte que .barra-filtros-fija.
    const filtrosFijos = window.matchMedia('(min-width: 48rem)');
    const barraDe = (caja) => (caja?.nextElementSibling?.classList.contains('asis-barra-h') ? caja.nextElementSibling : null);

    const igualar = (destino, origen) => {
        if (destino && Math.abs(destino.scrollLeft - origen.scrollLeft) > 1) {
            destino.scrollLeft = origen.scrollLeft;
        }
    };

    const ajustar = () => {
        const caja = raiz.querySelector('.asis-caja');
        const tabla = caja?.querySelector('table');
        const cabecera = tabla?.tHead;
        const principal = raiz.closest('main');
        if (!cabecera || !principal) {
            return;
        }

        // Primero todas las lecturas y después las escrituras, para no forzar recálculos intermedios.
        const filtros = filtrosFijos.matches ? raiz.querySelector('.barra-filtros-fija') : null;
        const tope = filtros ? filtros.getBoundingClientRect().bottom : principal.getBoundingClientRect().top;
        const maximo = Math.max(0, tabla.offsetHeight - cabecera.offsetHeight - 60);
        const desplazo = `translate3d(0px, ${Math.round(Math.min(maximo, Math.max(0, tope - tabla.getBoundingClientRect().top)))}px, 0px)`;
        const desborda = caja.scrollWidth > caja.clientWidth + 1;
        const ancho = `${caja.scrollWidth}px`;

        if (cabecera.style.transform !== desplazo) {
            cabecera.style.transform = desplazo;
        }

        const barra = barraDe(caja);
        if (!barra) {
            return;
        }
        if (barra.classList.contains('sin-uso') === desborda) {
            barra.classList.toggle('sin-uso', !desborda);
        }
        if (caja.classList.contains('con-barra') !== desborda) {
            caja.classList.toggle('con-barra', desborda);
        }
        if (barra.firstElementChild.style.width !== ancho) {
            barra.firstElementChild.style.width = ancho;
        }
        igualar(barra, caja);
    };

    let pendiente = false;
    const programar = () => {
        if (pendiente) {
            return;
        }
        pendiente = true;
        requestAnimationFrame(() => {
            pendiente = false;
            ajustar();
        });
    };

    // Fase de captura: los eventos de desplazamiento no suben por el árbol.
    document.addEventListener('scroll', (evento) => {
        const origen = evento.target;
        if (origen.classList?.contains('asis-barra-h')) {
            igualar(origen.previousElementSibling, origen);
        } else if (origen.classList?.contains('asis-caja')) {
            igualar(barraDe(origen), origen);
        } else if (origen.tagName === 'MAIN') {
            programar();
        }
    }, { capture: true, passive: true });

    window.addEventListener('resize', programar, { passive: true });

    // Livewire redibuja la tabla (cambio de mes o filtro): se vuelve a aplicar. Solo se vigila esta pantalla.
    new MutationObserver(programar).observe(raiz, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['class', 'style'],
    });

    programar();
};

const raizMatrizAsistencia = document.querySelector('[data-matriz-asistencia]');
if (raizMatrizAsistencia) {
    iniciarMatrizAsistencia(raizMatrizAsistencia);
}
