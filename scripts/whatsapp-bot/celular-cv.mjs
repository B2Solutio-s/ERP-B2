// Celular que la propia persona escribió en su CV. Se usa solo cuando WhatsApp no comparte su número (usa @usuario).
import fs from 'node:fs';
import { extractText, getDocumentProxy } from 'unpdf';

// Celular peruano: 9 dígitos que empiezan en 9 (987654321, 987 654 321, 987-654-321), con o sin +51.
const CELULAR = /(?<!\d)(?:\(?\+?\s?51\)?[\s.\-]*)?(9\d{2}[\s.\-]?\d{3}[\s.\-]?\d{3})(?!\d)/;

export function celularEnTexto(texto) {
    const hallado = String(texto).match(CELULAR);
    return hallado ? hallado[1].replace(/\D/g, '') : null;
}

/** Primer celular que aparece en el PDF (arriba suelen ir los datos de contacto); null si no hay o no se puede leer. */
export async function celularEnPdf(ruta) {
    try {
        const pdf = await getDocumentProxy(new Uint8Array(fs.readFileSync(ruta)), { verbosity: 0 });
        const { text } = await extractText(pdf, { mergePages: true });
        return celularEnTexto(text);
    } catch {
        return null; // PDF dañado o protegido: queda sin número
    }
}
