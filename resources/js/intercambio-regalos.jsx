import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import fondoEscritorio from '../images/intercambio-escritorio.webp';
import fondoMovil from '../images/intercambio-movil.webp';
import musicaNavidena from '../audio/foquitos-navidad.mp3';
import '../css/intercambio-regalos.css';

const raiz = document.getElementById('intercambio-regalos');

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
const iniciales = (nombre) => nombre.split(/[ ,]+/).filter(Boolean).slice(0, 2).map((parte) => parte[0]).join('').toUpperCase();

function AmbienteNavideno() {
    const [tocando, setTocando] = useState(false);
    const [volumen, setVolumen] = useState(45);
    const [errorAudio, setErrorAudio] = useState('');
    const reproductor = useRef(null);

    useEffect(() => {
        const audio = reproductor.current;
        let montado = true;
        audio.volume = 0.45;

        function intentarReproducir() {
            if (! audio.paused) return;
            audio.play().then(() => {
                if (montado) setErrorAudio('');
            }).catch(() => {
                // El navegador puede impedir el inicio automático; se reintenta al interactuar.
            });
        }

        function alVolver() {
            if (document.visibilityState === 'visible') intentarReproducir();
        }

        intentarReproducir();
        document.addEventListener('pointerdown', intentarReproducir);
        document.addEventListener('keydown', intentarReproducir);
        document.addEventListener('visibilitychange', alVolver);
        return () => {
            montado = false;
            document.removeEventListener('pointerdown', intentarReproducir);
            document.removeEventListener('keydown', intentarReproducir);
            document.removeEventListener('visibilitychange', alVolver);
            audio.pause();
        };
    }, []);

    return <div className="regalos-ambiente">
        <audio ref={reproductor} src={musicaNavidena} autoPlay loop preload="auto" onPlay={() => setTocando(true)} onPause={() => setTocando(false)} onError={() => setErrorAudio('No se pudo cargar la música.')} />
        <div className="regalos-ambiente-identidad"><span><strong>Música navideña</strong><small>Ambiente para el intercambio</small></span></div>
        <div className="regalos-ambiente-controles"><span className={`regalos-ecualizador ${tocando ? 'regalos-ecualizador-activo' : ''}`} aria-hidden="true"><i /><i /><i /><i /></span><label className="regalos-volumen">Volumen <input type="range" min="0" max="100" value={volumen} onChange={(evento) => { const nuevo = Number(evento.target.value); setVolumen(nuevo); if (reproductor.current) reproductor.current.volume = nuevo / 100; }} aria-label="Volumen de la música navideña" /></label></div>
        {errorAudio && <p className="regalos-error" role="alert">{errorAudio}</p>}
    </div>;
}

function BotonCopiar({ enlace, texto = 'Copiar enlace' }) {
    const [copiado, setCopiado] = useState(false);

    async function copiar() {
        try {
            await navigator.clipboard.writeText(enlace);
            setCopiado(true);
            window.setTimeout(() => setCopiado(false), 2500);
        } catch {
            window.prompt('Copia este enlace:', enlace);
        }
    }

    return <button type="button" className="regalos-copiar" onClick={copiar} title={enlace}>
        <span aria-hidden="true">{copiado ? '✓' : '↗'}</span> {copiado ? 'Copiado' : texto}
    </button>;
}

function FormularioDocumento({ alGuardar, hasta }) {
    const [documento, setDocumento] = useState('');
    const [identificado, setIdentificado] = useState(null);
    const [opciones, setOpciones] = useState(['', '', '']);
    const [buscando, setBuscando] = useState(false);
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState('');

    async function identificar(evento) {
        evento.preventDefault();
        setError('');
        setBuscando(true);

        try {
            const respuesta = await fetch(window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({ documento: documento.trim() }),
            });
            const resultado = await respuesta.json();
            if (respuesta.status === 403) await alGuardar();
            if (!respuesta.ok) throw new Error(respuesta.status === 429 ? 'Demasiados intentos. Espera un minuto antes de probar otra vez.' : resultado.message || 'No se pudo verificar el documento.');
            setIdentificado(resultado);
        } catch (fallo) {
            setError(fallo.message || 'No se pudo verificar el documento.');
        } finally {
            setBuscando(false);
        }
    }

    async function guardar(evento) {
        evento.preventDefault();
        setError('');
        setGuardando(true);

        try {
            const respuesta = await fetch(window.location.href, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({ documento: documento.trim(), opciones: opciones.map((opcion) => opcion.trim()) }),
            });
            const resultado = await respuesta.json();
            if (!respuesta.ok) {
                if (respuesta.status === 409) setIdentificado((actual) => ({ ...actual, registrado: true }));
                if (respuesta.status === 403) await alGuardar();
                throw new Error(resultado.errors?.opciones?.[0] || resultado.message || 'No se pudieron guardar las opciones.');
            }
            setIdentificado((actual) => ({ ...actual, registrado: true }));
            await alGuardar();
        } catch (fallo) {
            setError(fallo.message || 'No se pudieron guardar las opciones. Inténtalo de nuevo.');
        } finally {
            setGuardando(false);
        }
    }

    return <section className="regalos-registro" aria-labelledby="regalos-registro-titulo">
        <div className="regalos-registro-intro">
            <div><p className="regalos-eyebrow">Tu espacio de registro</p><h2 id="regalos-registro-titulo">Comparte tus tres ideas de regalo</h2><p>Ingresa el DNI o documento registrado en tu ficha para vincular tus opciones con tu nombre.</p></div>
        </div>
        <div className="regalos-presupuesto" role="note"><span>Presupuesto mínimo</span><strong>S/ 50</strong><span>por regalo</span></div>
        {hasta && <p className="regalos-plazo">Tienes hasta el <strong>{hasta}</strong> para registrar tus ideas.</p>}
        {!identificado && <form onSubmit={identificar} className="regalos-documento-formulario">
            <label className="regalos-campo"><span>DNI o documento de identidad</span><input value={documento} onChange={(evento) => setDocumento(evento.target.value.slice(0, 30))} type="text" maxLength={30} autoCapitalize="characters" autoComplete="off" required placeholder="Número registrado en tu ficha" /></label>
            <button type="submit" className="regalos-guardar" disabled={buscando}>{buscando ? 'Buscando…' : 'Continuar'}</button>
        </form>}
        {identificado && <div className="regalos-identificado">
            <div><p className="regalos-eyebrow">Nombre encontrado</p><strong>{identificado.nombre}</strong></div>
            <button type="button" onClick={() => { setIdentificado(null); setDocumento(''); setOpciones(['', '', '']); setError(''); }}>Usar otro documento</button>
        </div>}
        {identificado?.registrado && <div className="regalos-registrado"><span aria-hidden="true">✓</span><p>Las tres opciones de este trabajador ya fueron guardadas. Puedes consultarlas en la lista general.</p><a href="#regalos-lista-titulo">Ver lista general</a></div>}
        {identificado && !identificado.registrado && <form onSubmit={guardar} className="regalos-formulario">
            {opciones.map((opcion, indice) => <label key={indice} className="regalos-campo">
                <span>Opción {indice + 1}</span>
                <input value={opcion} onChange={(evento) => setOpciones(opciones.map((actual, posicion) => posicion === indice ? evento.target.value : actual))} maxLength={180} required placeholder={['Por ejemplo, un libro', 'Otra idea que te guste', 'Una tercera alternativa'][indice]} />
            </label>)}
            <div className="regalos-formulario-pie"><p>Recuerda que el presupuesto mínimo es de S/ 50. Revisa tus respuestas: solo podrás guardarlas una vez.</p><button type="submit" className="regalos-guardar" disabled={guardando}>{guardando ? 'Guardando…' : 'Guardar mis tres opciones'}</button></div>
        </form>}
        {error && <p className="regalos-error" role="alert">{error}</p>}
    </section>;
}

function RegistroCerrado() {
    return <section className="regalos-registro" aria-labelledby="regalos-registro-titulo">
        <div className="regalos-registro-intro">
            <div><p className="regalos-eyebrow">Registro cerrado</p><h2 id="regalos-registro-titulo">Ya terminó el plazo para registrar ideas</h2><p>Todavía puedes consultar la lista de ideas de tus compañeros.</p></div>
        </div>
    </section>;
}

function ControlRegistro({ registro, alCambiar }) {
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState('');

    async function cambiar() {
        const abierto = !registro.abierto;
        if (!window.confirm(abierto ? '¿Reactivar el registro? Quedará abierto hasta que lo vuelvas a cerrar.' : '¿Cerrar el registro? Nadie podrá registrar sus ideas hasta que lo reactives.')) return;

        setGuardando(true);
        setError('');
        try {
            const respuesta = await fetch(raiz.dataset.registroUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ abierto }),
            });
            if (!respuesta.ok) throw new Error('No se pudo cambiar el estado del registro.');
            alCambiar((await respuesta.json()).registro);
        } catch (fallo) {
            setError(fallo.message || 'No se pudo cambiar el estado del registro.');
        } finally {
            setGuardando(false);
        }
    }

    return <section className="regalos-compartir">
        <div><p className="regalos-eyebrow">Registro de ideas</p><h2>{registro.abierto ? 'Abierto' : 'Cerrado'}</h2><p>{!registro.abierto ? 'Nadie puede registrar ideas. La lista se sigue viendo.' : registro.hasta ? `Se cierra solo el ${registro.hasta}.` : 'Abierto sin fecha de cierre, hasta que lo cierres.'}</p></div>
        <button type="button" className="regalos-guardar" onClick={cambiar} disabled={guardando}>{guardando ? 'Guardando…' : registro.abierto ? 'Cerrar registro' : 'Reactivar registro'}</button>
        {error && <p className="regalos-error" role="alert">{error}</p>}
    </section>;
}

function TarjetaTrabajador({ trabajador, orden, registroAbierto }) {
    return <article className={`regalos-tarjeta ${trabajador.opciones ? 'regalos-tarjeta-lista' : ''}`} style={{ '--orden': Math.min(orden, 6) }}>
        <div className="regalos-foto">
            {trabajador.foto
                ? <img src={trabajador.foto} alt={`Foto de ${trabajador.nombre}`} loading="lazy" decoding="async" />
                : <span className="regalos-foto-iniciales" aria-hidden="true">{iniciales(trabajador.nombre)}</span>}
            <span className={`regalos-estado ${trabajador.opciones ? 'regalos-estado-listo' : ''}`}>{trabajador.opciones ? 'Lista lista' : 'Por participar'}</span>
        </div>
        <h3>{trabajador.nombre}</h3>
        {trabajador.opciones
            ? <ol className="regalos-opciones">{trabajador.opciones.map((opcion, posicion) => <li key={posicion}><span>{String(posicion + 1).padStart(2, '0')}</span><p>{opcion}</p></li>)}</ol>
            : <div className="regalos-pendiente"><span aria-hidden="true">✳</span><p>{registroAbierto ? 'Pronto compartirá sus tres ideas de regalo.' : 'No registró ideas de regalo.'}</p></div>}
    </article>;
}

function IntercambioRegalos() {
    const modo = raiz.dataset.modo;
    const [datos, setDatos] = useState(null);
    const [error, setError] = useState('');
    const [busqueda, setBusqueda] = useState('');
    const [filtro, setFiltro] = useState('todos');
    const [enviandoCorreos, setEnviandoCorreos] = useState(false);
    const [resultadoEnvio, setResultadoEnvio] = useState('');
    const [errorEnvio, setErrorEnvio] = useState('');

    async function cargar() {
        const respuesta = await fetch(raiz.dataset.datosUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!respuesta.ok) throw new Error('No se pudo cargar la lista. Actualiza la página para intentarlo de nuevo.');
        setDatos(await respuesta.json());
    }

    async function enviarCorreos() {
        const cantidad = datos?.correos?.disponibles ?? 0;
        if (!cantidad || !window.confirm(`Se enviará el enlace del intercambio a ${cantidad} trabajadores vigentes, en correos individuales. ¿Continuar?`)) return;

        setEnviandoCorreos(true);
        setResultadoEnvio('');
        setErrorEnvio('');
        try {
            const respuesta = await fetch(raiz.dataset.correosUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            });
            const resultado = await respuesta.json();
            if (!respuesta.ok) throw new Error(respuesta.status === 429 ? 'Ya se solicitó un envío. Espera cinco minutos antes de volver a intentarlo.' : resultado.message || 'No se pudieron encolar los correos.');
            setResultadoEnvio(resultado.message);
            setDatos((actual) => ({ ...actual, correos: resultado.correos }));
        } catch (fallo) {
            setErrorEnvio(fallo.message || 'No se pudieron encolar los correos.');
        } finally {
            setEnviandoCorreos(false);
        }
    }

    useEffect(() => { cargar().catch((fallo) => setError(fallo.message)); }, []);

    const trabajadores = datos?.trabajadores ?? [];
    const registrados = trabajadores.filter((trabajador) => trabajador.opciones).length;
    const porcentaje = trabajadores.length ? Math.round(registrados * 100 / trabajadores.length) : 0;
    const visibles = useMemo(() => trabajadores.filter((trabajador) => {
        const coincide = trabajador.nombre.toLocaleLowerCase('es').includes(busqueda.trim().toLocaleLowerCase('es'));
        return coincide && (filtro === 'todos' || (filtro === 'registrados' ? trabajador.opciones : !trabajador.opciones));
    }), [trabajadores, busqueda, filtro]);

    return <main className="regalos-pagina">
        <div className="regalos-contenedor">
            <div className="regalos-hero"><picture><source media="(max-width: 700px)" srcSet={fondoMovil} /><img src={fondoEscritorio} loading="eager" decoding="async" fetchPriority="high" alt="B2 Personas. Ideas para el intercambio, edición 2026. Conoce las tres opciones de regalo de cada trabajador y encuentra algo que le haga ilusión." /></picture><div className="regalos-copos" aria-hidden="true">{Array.from({ length: 16 }, (_, indice) => <span key={indice} style={{ '--posicion': `${(indice * 37 + 9) % 100}%`, '--tamano': `${3 + indice % 4}px`, '--duracion': `${8 + indice % 6}s`, '--retraso': `${-indice * 1.7}s`, '--desplazamiento': `${indice % 2 ? -24 : 24}px` }} />)}</div></div>
            <div className="regalos-hero-movil"><strong>Ideas para el intercambio</strong><span>Conoce las tres opciones de regalo de cada trabajador.</span></div>
            <AmbienteNavideno />

            {error && <p className="regalos-error regalos-error-carga" role="alert">{error}</p>}
            {!datos && !error && <p className="regalos-cargando" role="status">Preparando la lista…</p>}

            {datos && <>
                {modo === 'admin' && <section className="regalos-compartir"><div><p className="regalos-eyebrow">Enlace único del túnel</p><h2>Comparte la lista con el equipo</h2><p>Con este mismo enlace todos pueden ver la lista. Cada trabajador vigente ingresa el documento registrado en su ficha para guardar sus tres opciones una sola vez.</p></div><div className="regalos-compartir-accion"><input aria-label="Enlace único del intercambio" readOnly value={datos.enlace_lista} onFocus={(evento) => evento.target.select()} /><BotonCopiar enlace={datos.enlace_lista} /></div><div className="regalos-envio"><p><strong>{datos.correos?.disponibles ?? 0}</strong> de <strong>{datos.correos?.vigentes ?? 0}</strong> trabajadores vigentes tienen un correo válido. Se usa primero el corporativo; si falta, el personal.</p>{datos.correos?.sin_correo?.length > 0 && <div className="regalos-sin-correo"><strong>Falta actualizar el correo de:</strong><ul>{datos.correos.sin_correo.map((nombre) => <li key={nombre}>{nombre}</li>)}</ul></div>}<button type="button" className="regalos-guardar" onClick={enviarCorreos} disabled={enviandoCorreos || !datos.correos?.disponibles}>{enviandoCorreos ? 'Encolando correos…' : 'Enviar enlace por correo'}</button>{resultadoEnvio && <p className="regalos-envio-exito" role="status">{resultadoEnvio}</p>}{errorEnvio && <p className="regalos-error" role="alert">{errorEnvio}</p>}</div></section>}

                {modo === 'admin' && <ControlRegistro registro={datos.registro} alCambiar={(registro) => setDatos((actual) => ({ ...actual, registro }))} />}

                {modo === 'publico' && (datos.registro.abierto ? <FormularioDocumento alGuardar={cargar} hasta={datos.registro.hasta} /> : <RegistroCerrado />)}

                <section className="regalos-tablero" aria-labelledby="regalos-lista-titulo">
                    <div className="regalos-tablero-cabecera"><div><p className="regalos-eyebrow">EL TABLERO DEL INTERCAMBIO</p><h2 id="regalos-lista-titulo">Ideas para tu amigo secreto</h2><p>Explora las opciones de regalo del equipo. Cada persona registra sus tres ideas una sola vez.</p></div><div className="regalos-contador"><strong>{registrados}<span>/{trabajadores.length}</span></strong><small>listas registradas</small></div></div>
                    <div className="regalos-progreso" role="progressbar" aria-label="Listas registradas" aria-valuenow={registrados} aria-valuemin="0" aria-valuemax={trabajadores.length}><span style={{ width: `${porcentaje}%` }} /></div>
                    <div className="regalos-herramientas"><label className="regalos-buscar"><span aria-hidden="true">⌕</span><input type="search" value={busqueda} onChange={(evento) => setBusqueda(evento.target.value)} placeholder="Busca a tu amigo secreto" aria-label="Buscar a tu amigo secreto por nombre" /></label><div className="regalos-filtros" role="group" aria-label="Filtrar trabajadores">{[['todos', 'Todos'], ['registrados', 'Con opciones'], ['pendientes', 'Pendientes']].map(([valor, texto]) => <button key={valor} type="button" className={filtro === valor ? 'activo' : ''} onClick={() => setFiltro(valor)}>{texto}</button>)}</div></div>
                    {visibles.length ? <div className="regalos-cuadricula">{visibles.map((trabajador, indice) => <TarjetaTrabajador key={trabajador.id} trabajador={trabajador} orden={indice} registroAbierto={datos.registro.abierto} />)}</div> : <p className="regalos-sin-resultados">No encontramos a esa persona con los filtros actuales.</p>}
                </section>
            </>}
            <footer className="regalos-pie">B2 · Los mejores regalos empiezan por escuchar.</footer>
        </div>
    </main>;
}

if (raiz) createRoot(raiz).render(<IntercambioRegalos />);
