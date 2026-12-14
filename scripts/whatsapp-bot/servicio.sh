#!/usr/bin/env bash
# Arranca el bot de extracción de leads de WhatsApp (lo vigila cron; flock evita que haya dos copias):
#   */2 * * * * /usr/bin/flock -n $HOME/tools/whatsapp-bot/servicio.lock /home/b2admin/apps/ERP-B2/scripts/whatsapp-bot/servicio.sh
# Chrome necesita librerías del sistema que se instalaron sin root junto a Playwright.
export LD_LIBRARY_PATH="$HOME/tools/playwright/libs/extraido/usr/lib/x86_64-linux-gnu:${LD_LIBRARY_PATH:-}"
# --harmony-iterator-helpers: el lector de PDF (unpdf) usa «Iterator», que Node 20 trae desactivado.
mkdir -p "$HOME/tools/whatsapp-bot"
cd "$(dirname "$0")" && exec node --harmony-iterator-helpers servicio.mjs >> "$HOME/tools/whatsapp-bot/servicio.log" 2>&1
