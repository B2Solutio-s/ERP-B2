// Bot de extracción de leads del WhatsApp Business de RRHH (módulo «Extracción de leads» del ERP).
//
// Corre en el servidor, fuera de Docker (necesita Chrome), vigilado por cron con flock (ver servicio.sh).
// Habla con el ERP por archivos en storage/app/private/whatsapp/ (ver App\Services\ExtraccionLeads):
//   - Cada 5 s escribe estado.json (latido, fase, QR si la sesión se cerró).
//   - Cuando aparece solicitud.json abre WhatsApp Web como «dispositivo vinculado», revisa con calma los chats con
//     mensajes desde la fecha pedida, descarga los documentos e imágenes que envió cada persona, deja el lote en
//     lotes/{id}.json y ejecuta `php artisan whatsapp:importar {id}` dentro del contenedor.
//
// Solo lectura: NO envía mensajes, NO marca como leído, NO se pone «en línea». Pausas al azar entre chats.
// La sesión de WhatsApp (credenciales del dispositivo vinculado) vive FUERA del repositorio: $WHATSAPP_SESION.

import { execFile } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import QRCode from 'qrcode';
import wweb from 'whatsapp-web.js';
import { celularEnPdf } from './celular-cv.mjs';

const { Client, LocalAuth } = wweb;

const DIR = path.dirname(new URL(import.meta.url).pathname);
const RAIZ = path.resolve(DIR, '../..');
const DATOS = path.join(RAIZ, 'storage/app/private/whatsapp');
const SESION = process.env.WHATSAPP_SESION || path.join(os.homedir(), 'tools/whatsapp-bot/sesion');
const CONTENEDOR = process.env.ERP_CONTENEDOR || 'erp-b2-laravel.test-1';

const MENSAJES_POR_CHAT = 40;
const TIPOS_ARCHIVO = ['document', 'image']; // CV en PDF/Word o foto; no stickers, audios ni videos
const MAXIMO_BYTES = 15 * 1024 * 1024;
const EXTENSIONES = {
    'application/pdf': 'pdf', 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/heic': 'heic',
    'application/msword': 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'docx',
};
const EXTENSIONES_PERMITIDAS = new Set([...Object.values(EXTENSIONES), 'jpeg', 'xls', 'xlsx', 'odt', 'rtf', 'txt']);
// La librería se presenta como «Chrome 101 en Mac» y WhatsApp Web se queda colgado: se usa la identidad real.
const AGENTE = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/146.0.0.0 Safari/537.36';

const pausa = (min, max) => new Promise((r) => setTimeout(r, min + Math.random() * (max - min)));
const log = (...a) => console.log(`[${new Date().toLocaleString('sv-SE', { timeZone: 'America/Lima' })}]`, ...a);
const iso = (segundos) => new Date(segundos * 1000).toISOString();

fs.mkdirSync(DATOS, { recursive: true, mode: 0o700 });

// ---------------------------------------------------------------
// Estado que lee el ERP
// ---------------------------------------------------------------

const estado = {
    fase: 'inactivo',
    mensaje: '',
    sesion: fs.existsSync(path.join(SESION, 'session-rrhh')) ? 'vinculada' : 'sin_vincular',
    extraccion_id: null,
    qr: null,
    progreso: null,
};

function escribirEstado() {
    const temporal = path.join(DATOS, '.estado.tmp');
    fs.writeFileSync(temporal, JSON.stringify({ ...estado, latido: new Date().toISOString() }), { mode: 0o600 });
    fs.renameSync(temporal, path.join(DATOS, 'estado.json'));
}

function publicar(cambios) {
    Object.assign(estado, cambios);
    escribirEstado();
}

function leerSolicitud() {
    const ruta = path.join(DATOS, 'solicitud.json');
    if (!fs.existsSync(ruta)) return null;
    try {
        const solicitud = JSON.parse(fs.readFileSync(ruta, 'utf8'));
        fs.rmSync(ruta, { force: true });
        return Number.isInteger(solicitud.extraccion_id) && solicitud.desde ? solicitud : null;
    } catch {
        fs.rmSync(ruta, { force: true });
        return null;
    }
}

function artisan(args) {
    return new Promise((resolve, reject) => {
        execFile('docker', ['exec', '-u', 'sail', CONTENEDOR, 'php', 'artisan', ...args], { timeout: 5 * 60 * 1000 },
            (error, stdout, stderr) => (error ? reject(new Error((stderr || stdout || error.message).trim().slice(-300))) : resolve(stdout.trim())));
    });
}

// ---------------------------------------------------------------
// Sesión de WhatsApp Web
// ---------------------------------------------------------------

function opciones() {
    return {
        authStrategy: new LocalAuth({ clientId: 'rrhh', dataPath: SESION }),
        puppeteer: { headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] },
        authTimeoutMs: 120000,
        userAgent: AGENTE,
        webVersionCache: { type: 'none' }, // la copia guardada de la página deja colgadas las siguientes corridas
        takeoverOnConflict: true,
        takeoverTimeoutMs: 5000,
    };
}

/** Sale de la página antes de cerrar (como al cerrar una pestaña) para que WhatsApp suelte la sesión. */
async function cerrar(client) {
    try { await Promise.race([client.pupPage?.goto('about:blank'), pausa(8000, 8000)]); } catch { /* ya cerrada */ }
    await pausa(2000, 3000);
    try { await client.destroy(); } catch { /* ya cerrado */ }
}

/** Abre WhatsApp Web, espera a que esté estable, ejecuta trabajo(client) y cierra. */
function conWhatsapp(trabajo) {
    return new Promise((resolve, reject) => {
        const client = new Client(opciones());
        let listo = false;
        let corriendo = false;
        let terminado = false;
        let intentos = 0;
        let temporizador = null;

        const fin = async (error, valor) => {
            if (terminado) return;
            terminado = true;
            clearInterval(vigilante);
            clearTimeout(limiteVincular);
            clearTimeout(limiteTotal);
            clearTimeout(temporizador);
            await cerrar(client);
            if (error) reject(error); else resolve(valor);
        };

        const limiteVincular = setTimeout(() => {
            if (!listo) {
                fin(new Error(estado.fase === 'qr'
                    ? 'No se escaneó el QR a tiempo. Vuelve a intentarlo con el celular de RRHH a la mano.'
                    : 'WhatsApp Web no terminó de cargar. Vuelve a intentarlo en unos minutos.'));
            }
        }, 5 * 60 * 1000);
        const limiteTotal = setTimeout(() => fin(new Error('La extracción tardó demasiado y se detuvo.')), 40 * 60 * 1000);

        const correr = async () => {
            if (corriendo || terminado) return;
            corriendo = true;
            intentos++;
            try {
                await client.sendPresenceUnavailable();
                fin(null, await trabajo(client));
            } catch (e) {
                corriendo = false;
                log('Revisión interrumpida:', String(e?.message || e).slice(0, 150));
                if (intentos >= 3) return fin(e);
                temporizador = setTimeout(correr, 30000);
            }
        };

        client.on('qr', async (qr) => {
            publicar({ fase: 'qr', sesion: 'sin_vincular', qr: await QRCode.toDataURL(qr, { width: 320, margin: 1 }), mensaje: 'La sesión está cerrada: escanea el QR con el WhatsApp Business de RRHH.' });
        });
        client.on('authenticated', () => publicar({ fase: 'sincronizando', sesion: 'vinculada', qr: null, mensaje: 'Vinculado. Cargando WhatsApp…' }));
        client.on('auth_failure', (m) => fin(new Error(`Falló la vinculación: ${m}`)));
        client.on('disconnected', (motivo) => {
            if (terminado) return;
            if (motivo === 'LOGOUT') publicar({ sesion: 'sin_vincular' });
            fin(new Error(`WhatsApp se desconectó (${motivo}).`));
        });
        client.on('ready', () => {
            listo = true;
            clearTimeout(limiteVincular);
            publicar({ fase: 'sincronizando', sesion: 'vinculada', qr: null, mensaje: 'Esperando a que WhatsApp termine de sincronizar…' });
            clearTimeout(temporizador);
            if (!corriendo) temporizador = setTimeout(correr, 30000); // WhatsApp Web se recarga solo al sincronizar
        });

        // Si una corrida anterior se cortó, WhatsApp dice «abierto en otra ventana» y la librería no carga: «Usar aquí».
        const vigilante = setInterval(async () => {
            if (listo) return clearInterval(vigilante);
            try {
                const pulsado = await client.pupPage?.evaluate(() => {
                    const boton = [...document.querySelectorAll('button, div[role=button]')]
                        .find((b) => ['Usar aquí', 'Use here'].includes(b.innerText.trim()));
                    boton?.click();
                    return !!boton;
                });
                if (pulsado) log('Había una sesión anterior abierta: se pulsó «Usar aquí».');
            } catch { /* la página se está recargando */ }
        }, 5000);

        client.initialize().catch((e) => fin(e));
    });
}

// ---------------------------------------------------------------
// Extracción
// ---------------------------------------------------------------

/**
 * Número de celular del chat. WhatsApp muestra a muchos solo por su «LID» o su usuario, pero cuando la persona le
 * escribió a RRHH suele tener su número asociado: se pide esa asociación (con un reintento por si aún no cargó).
 * Si WhatsApp no lo tiene, queda sin número y se registra con su usuario (@…), si tiene.
 */
async function numeroDe(client, chat) {
    if (chat.id.server === 'c.us') return chat.id.user;
    for (let intento = 0; intento < 2; intento++) {
        try {
            const [r] = await client.getContactLidAndPhone([chat.id._serialized]);
            if (r?.pn) return String(r.pn).split('@')[0];
        } catch { /* se reintenta */ }
        await pausa(2000, 4000);
    }
    return null;
}

/**
 * Nombre de usuario (@…) y nombre de perfil, leídos de la ficha interna del contacto en WhatsApp Web: la librería
 * no trae el usuario, y su «pushname» puede venir vacío si WhatsApp todavía no cargó la ficha de un chat nuevo.
 */
async function datosDelContacto(client, chatId) {
    try {
        return await client.pupPage.evaluate((id) => {
            const contacto = window.require('WAWebCollections').Contact.get(id);
            const getters = window.require('WAWebContactGetters');
            const leer = (nombre) => { try { return getters[nombre]?.(contacto) || null; } catch { return null; } };
            const datos = contacto?.attributes || contacto || {};
            return {
                usuario: typeof datos.username === 'string' && datos.username.trim() !== '' ? datos.username.trim() : null,
                perfil: datos.pushname || leer('getPushname') || leer('getNotifyName') || leer('getVerifiedName') || null,
            };
        }, chatId);
    } catch {
        return { usuario: null, perfil: null };
    }
}

/** Descarga los documentos e imágenes que envió la persona. Devuelve rutas relativas al disco «local» del ERP. */
async function descargarArchivos(mensajes, extraccionId, chatClave) {
    const archivos = [];
    const relativa = `whatsapp/archivos/${extraccionId}/${chatClave}`;
    const carpeta = path.join(DATOS, 'archivos', String(extraccionId), chatClave);

    for (const m of mensajes) {
        if (!m.hasMedia || !TIPOS_ARCHIVO.includes(m.type)) continue;
        await pausa(2000, 4000);
        const base = { mensaje_id: m.id._serialized, tipo: m.type, fecha: iso(m.timestamp) };
        try {
            const media = await m.downloadMedia();
            if (!media?.data) { archivos.push({ ...base, error: 'ya no está disponible en WhatsApp' }); continue; }
            const bytes = Buffer.from(media.data, 'base64');
            if (bytes.length > MAXIMO_BYTES) { archivos.push({ ...base, error: 'supera 15 MB' }); continue; }
            const mime = (media.mimetype || '').split(';')[0];
            const extension = (EXTENSIONES[mime] || media.filename?.split('.').pop() || '').toLowerCase();
            if (!EXTENSIONES_PERMITIDAS.has(extension)) { archivos.push({ ...base, error: `tipo no admitido (${mime || 'desconocido'})` }); continue; }
            fs.mkdirSync(carpeta, { recursive: true, mode: 0o700 });
            const nombre = `${archivos.length + 1}.${extension}`;
            fs.writeFileSync(path.join(carpeta, nombre), bytes, { mode: 0o600 });
            archivos.push({ ...base, mime, nombre_original: media.filename || null, ruta: `${relativa}/${nombre}` });
        } catch (e) {
            archivos.push({ ...base, error: String(e?.message || e).slice(0, 120) });
        }
    }
    return archivos;
}

/** Celular escrito en su CV en PDF (las fotos y los Word no se leen). */
async function celularDelCv(archivos) {
    for (const a of archivos) {
        if (a.mime !== 'application/pdf' || !a.ruta) continue;
        const celular = await celularEnPdf(path.join(DATOS, '..', a.ruta));
        if (celular) return celular;
    }
    return null;
}

async function extraer(client, solicitud) {
    const id = solicitud.extraccion_id;
    const desde = Date.parse(solicitud.desde) / 1000;
    publicar({ fase: 'revisando', mensaje: 'Buscando chats con mensajes nuevos…' });

    const chats = (await client.getChats()).filter(
        (c) => !c.isGroup && ['c.us', 'lid'].includes(c.id.server) && (c.timestamp || 0) >= desde,
    );
    log(`Extracción ${id}: ${chats.length} chats con movimiento desde ${solicitud.desde}.`);

    const leads = [];
    let omitidosAgenda = 0;

    for (const [i, chat] of chats.entries()) {
        publicar({ mensaje: `Revisando chat ${i + 1} de ${chats.length}…`, progreso: { hechos: i, total: chats.length } });
        await pausa(3000, 7000);

        const contacto = await chat.getContact();
        if (contacto.isMyContact) { omitidosAgenda++; continue; } // guardado en la agenda de RRHH: no es un lead nuevo

        const mensajes = (await chat.fetchMessages({ limit: MENSAJES_POR_CHAT }))
            .filter((m) => m.timestamp >= desde && !m.fromMe)
            .sort((a, b) => a.timestamp - b.timestamp);
        if (!mensajes.length) continue; // solo escribió RRHH

        const ficha = await datosDelContacto(client, chat.id._serialized);
        const numero = await numeroDe(client, chat);
        const archivos = await descargarArchivos(mensajes, id, chat.id.user);
        leads.push({
            chat: chat.id.user,
            numero,
            numero_cv: numero ? null : await celularDelCv(archivos),
            usuario: ficha.usuario ? `@${ficha.usuario.replace(/^@+/, '')}` : null,
            nombre_perfil: contacto.pushname || ficha.perfil || null,
            primer_mensaje: iso(mensajes[0].timestamp),
            mensajes: mensajes.filter((m) => m.type === 'chat' && m.body).map((m) => ({ fecha: iso(m.timestamp), texto: m.body.slice(0, 500) })),
            archivos,
        });
    }

    publicar({ progreso: { hechos: chats.length, total: chats.length } });
    fs.mkdirSync(path.join(DATOS, 'lotes'), { recursive: true, mode: 0o700 });
    fs.writeFileSync(path.join(DATOS, 'lotes', `${id}.json`), JSON.stringify({
        extraccion_id: id, desde: solicitud.desde, chats_revisados: chats.length, omitidos_agenda: omitidosAgenda, leads,
    }), { mode: 0o600 });
    log(`Extracción ${id}: ${leads.length} leads, ${leads.flatMap((l) => l.archivos).filter((a) => a.ruta).length} archivos.`);
}

async function ejecutar(solicitud) {
    const id = solicitud.extraccion_id;
    log(`Extracción ${id} solicitada (desde ${solicitud.desde}).`);
    publicar({ fase: 'abriendo', extraccion_id: id, qr: null, progreso: null, mensaje: 'Abriendo WhatsApp…' });
    try {
        try {
            await conWhatsapp((client) => extraer(client, solicitud));
        } catch (e) {
            // Si WhatsApp Web se quedó trabado al abrir (no si faltó escanear el QR), se intenta una vez más.
            if (!String(e?.message).includes('no terminó de cargar')) throw e;
            log(`Extracción ${id}: WhatsApp Web no cargó, se reintenta en 30 s.`);
            publicar({ fase: 'abriendo', qr: null, mensaje: 'WhatsApp tardó en abrir, reintentando…' });
            await pausa(30000, 30000);
            await conWhatsapp((client) => extraer(client, solicitud));
        }
        publicar({ fase: 'importando', mensaje: 'Cargando en Gestión de candidatos…' });
        const resultado = await artisan(['whatsapp:importar', String(id)]);
        log(`Extracción ${id} importada: ${resultado.split('\n').pop()}`);
        publicar({ fase: 'terminado', qr: null, mensaje: 'Extracción terminada.' });
    } catch (e) {
        const mensaje = String(e?.message || e).slice(0, 300);
        log(`Extracción ${id} falló: ${mensaje}`);
        publicar({ fase: 'error', qr: null, mensaje });
        await artisan(['whatsapp:importar', String(id), `--error=${mensaje}`]).catch((x) => log('No se pudo registrar el error:', x.message));
    }
}

// ---------------------------------------------------------------
// Bucle principal
// ---------------------------------------------------------------

process.on('unhandledRejection', (e) => log('(aviso) error suelto de la librería:', String(e?.message || e).slice(0, 160)));
for (const senal of ['SIGINT', 'SIGTERM']) process.on(senal, () => { publicar({ fase: 'inactivo', mensaje: 'Servicio detenido.' }); process.exit(0); });

log(`Servicio iniciado. Datos: ${DATOS}`);
publicar({ fase: 'inactivo', mensaje: 'Esperando solicitudes.' });
setInterval(escribirEstado, 5000);

for (;;) {
    const solicitud = leerSolicitud();
    if (solicitud) await ejecutar(solicitud);
    await pausa(4000, 4000);
}
