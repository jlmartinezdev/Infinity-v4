import html2canvas from 'html2canvas';

/**
 * No incluir en la captura la fila "Descargar PDF" (visible en pantalla, oculta al imprimir).
 */
function ignoreElements(el) {
  if (!el || el.nodeType !== 1) return false;
  if (el.classList && el.classList.contains('print:hidden')) return true;
  return false;
}

/**
 * En el documento clonado, anula modo oscuro / grises de Tailwind para que la
 * captura sea papel blanco y texto negro (como impresión térmica).
 */
function aplicarEstilosCapturaClara(clonedDoc) {
  const style = clonedDoc.createElement('style');
  style.setAttribute('data-recibo-captura', '1');
  style.textContent = `
    #recibo-contenido,
    #recibo-contenido .recibo-termico,
    [id^="recibo-captura-"] {
      background-color: #ffffff !important;
      background: #ffffff !important;
    }
    .recibo-termico {
      border-color: #e5e7eb !important;
      box-shadow: none !important;
    }
    .recibo-termico * {
      color: #111827 !important;
      -webkit-text-fill-color: #111827 !important;
    }
    .recibo-termico svg:not(.qr-sorteo) {
      stroke: #111827 !important;
      color: #111827 !important;
    }
    svg.qr-sorteo,
    svg.qr-sorteo * {
      stroke: none !important;
    }
    .recibo-linea {
      border-top-color: #9ca3af !important;
    }
    .recibo-termico [class*="border-l"] {
      border-left-color: #d1d5db !important;
    }
    .recibo-termico img {
      background-color: #ffffff !important;
    }
  `;
  const parent = clonedDoc.head || clonedDoc.documentElement;
  parent.appendChild(style);
}

/**
 * Ancho de salida ~1400 px para que el comprobante se lea nítido en el celular.
 * Baja la escala si el recibo es muy largo y se pasaría del límite del canvas.
 */
function escalaCaptura(el) {
  const w = Math.max(el.scrollWidth || el.offsetWidth || 320, 1);
  const h = Math.max(el.scrollHeight || el.offsetHeight || 800, 1);
  const porAncho = 1400 / w;
  const porAlto = 12000 / h;
  return Math.max(2, Math.min(4, porAncho, porAlto));
}

async function canvasDelRecibo(el, scale) {
  return html2canvas(el, {
    scale,
    useCORS: true,
    allowTaint: false,
    backgroundColor: '#ffffff',
    logging: false,
    ignoreElements,
    onclone(clonedDoc) {
      aplicarEstilosCapturaClara(clonedDoc);
    },
  });
}

function blobDesdeCanvas(canvas, type, quality) {
  return new Promise((resolve, reject) => {
    canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('toBlob'))), type, quality);
  });
}

async function capturarRecibo(el) {
  let canvas;
  try {
    canvas = await canvasDelRecibo(el, escalaCaptura(el));
  } catch (err) {
    console.warn('Captura en alta resolución:', err);
    canvas = await canvasDelRecibo(el, 2);
  }

  let blob = await blobDesdeCanvas(canvas, 'image/png');
  if (blob.size > 4.5 * 1024 * 1024) {
    blob = await blobDesdeCanvas(canvas, 'image/jpeg', 0.92);
  }
  return blob;
}

async function copyElementAsImage(el, button) {
  const originalHtml = button ? button.innerHTML : '';
  try {
    if (button) {
      button.disabled = true;
      button.innerHTML =
        '<span class="inline-flex items-center gap-1.5"><svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Copiando…</span>';
    }

    const blob = await capturarRecibo(el);

    const mime = blob.type || 'image/png';
    if (navigator.clipboard && window.ClipboardItem) {
      try {
        await navigator.clipboard.write([new ClipboardItem({ [mime]: blob })]);
        if (button) {
          button.innerHTML =
            '<span class="inline-flex items-center gap-1.5"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>Copiado</span>';
          setTimeout(() => {
            button.innerHTML = originalHtml;
            button.disabled = false;
          }, 2200);
        }
        return;
      } catch (clipErr) {
        console.warn('Clipboard image:', clipErr);
      }
    }

    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = mime === 'image/jpeg' ? 'recibo.jpg' : 'recibo.png';
    a.rel = 'noopener';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
    if (button) {
      button.innerHTML =
        '<span class="inline-flex items-center gap-1.5">Descargado (portapapeles no disponible)</span>';
      setTimeout(() => {
        button.innerHTML = originalHtml;
        button.disabled = false;
      }, 3500);
    } else {
      alert('No se pudo copiar al portapapeles; se descargó recibo.png.');
    }
  } catch (e) {
    console.error(e);
    alert(
      'No se pudo generar la imagen del recibo. Probá de nuevo o usá "Imprimir recibo".'
    );
    if (button) {
      button.innerHTML = originalHtml;
      button.disabled = false;
    }
  }
}

function digitosTelefono(s) {
  return String(s || '').replace(/\D/g, '');
}

function csrfToken() {
  const meta = document.querySelector('meta[name="csrf-token"]');
  return meta ? meta.getAttribute('content') || '' : '';
}

function initEnvioImagenWhatsApp() {
  const modal = document.getElementById('modal-wa-imagen');
  if (!modal) return;

  const inputOtro = document.getElementById('wa-imagen-telefono-otro');
  const telLabel = document.getElementById('wa-imagen-tel-registrado');
  const radioReg = modal.querySelector('input[name="destino_imagen"][value="registrado"]');
  const radioOtro = modal.querySelector('input[name="destino_imagen"][value="otro"]');
  const labelReg = document.getElementById('wa-imagen-label-registrado');
  const btnEnviar = document.getElementById('btn-wa-imagen-enviar');
  const estadoEl = document.getElementById('wa-imagen-estado');
  const radios = modal.querySelectorAll('input[name="destino_imagen"]');

  const estado = { url: '', target: '', archivo: 'recibo.png', telRegistrado: '', enviando: false };

  function destinoActual() {
    const checked = modal.querySelector('input[name="destino_imagen"]:checked');
    return checked ? checked.value : '';
  }

  function syncDestino() {
    const esOtro = destinoActual() === 'otro';
    if (inputOtro) {
      inputOtro.disabled = !esOtro;
      inputOtro.required = esOtro;
    }
  }

  function pintarEstado(texto, ok) {
    if (!estadoEl) return;
    estadoEl.textContent = texto || '';
    estadoEl.classList.remove('hidden', 'text-red-600', 'dark:text-red-400', 'text-emerald-700', 'dark:text-emerald-300');
    if (!texto) {
      estadoEl.classList.add('hidden');
      return;
    }
    estadoEl.classList.add(ok ? 'text-emerald-700' : 'text-red-600');
    estadoEl.classList.add(ok ? 'dark:text-emerald-300' : 'dark:text-red-400');
  }

  function abrir(btn) {
    estado.url = btn.getAttribute('data-url') || '';
    estado.target = btn.getAttribute('data-target') || '#recibo-contenido';
    estado.archivo = btn.getAttribute('data-archivo') || 'recibo.png';
    estado.telRegistrado = (btn.getAttribute('data-telefono') || '').trim();
    estado.enviando = false;
    if (telLabel) {
      telLabel.textContent = estado.telRegistrado || 'Sin teléfono en el cliente';
    }
    if (labelReg) {
      labelReg.classList.toggle('opacity-50', estado.telRegistrado === '');
    }
    if (radioReg) {
      radioReg.disabled = estado.telRegistrado === '';
      radioReg.checked = estado.telRegistrado !== '';
    }
    if (radioOtro) {
      radioOtro.checked = estado.telRegistrado === '';
    }
    if (inputOtro) inputOtro.value = '';
    if (btnEnviar) {
      btnEnviar.disabled = false;
      btnEnviar.textContent = 'Enviar imagen';
    }
    pintarEstado('', true);
    syncDestino();
    modal.classList.remove('hidden');
    modal.setAttribute('aria-hidden', 'false');
    if (destinoActual() === 'otro' && inputOtro) inputOtro.focus();
  }

  function cerrar() {
    if (estado.enviando) return;
    modal.classList.add('hidden');
    modal.setAttribute('aria-hidden', 'true');
  }

  document.querySelectorAll('[data-wa-abrir-imagen]').forEach((btn) => {
    btn.addEventListener('click', () => abrir(btn));
  });

  modal.querySelectorAll('[data-wa-imagen-cerrar]').forEach((el) => {
    el.addEventListener('click', cerrar);
  });
  radios.forEach((r) => r.addEventListener('change', syncDestino));
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !modal.classList.contains('hidden')) cerrar();
  });

  if (!btnEnviar) return;

  btnEnviar.addEventListener('click', async () => {
    if (estado.enviando) return;
    const destino = destinoActual();
    let telefono = '';
    let guardar = '0';
    if (destino === 'otro') {
      telefono = inputOtro ? inputOtro.value.trim() : '';
      if (telefono === '') {
        pintarEstado('Ingresá el número de WhatsApp.', false);
        if (inputOtro) inputOtro.focus();
        return;
      }
      const distinto = digitosTelefono(telefono) !== digitosTelefono(estado.telRegistrado);
      if (distinto) {
        const msg = estado.telRegistrado
          ? '¿Guardar este número (' + telefono + ') como teléfono del cliente?\n\nReemplaza el actual: ' + estado.telRegistrado
          : '¿Guardar este número (' + telefono + ') como teléfono del cliente?';
        if (window.confirm(msg)) guardar = '1';
      }
    }

    const el = document.querySelector(estado.target);
    if (!el || !estado.url) {
      pintarEstado('No se encontró el comprobante para generar la imagen.', false);
      return;
    }

    estado.enviando = true;
    btnEnviar.disabled = true;
    btnEnviar.textContent = 'Generando imagen…';
    pintarEstado('', true);

    try {
      const blob = await capturarRecibo(el);
      const nombre = blob.type === 'image/jpeg'
        ? estado.archivo.replace(/\.png$/i, '.jpg')
        : estado.archivo;
      btnEnviar.textContent = 'Enviando…';

      const fd = new FormData();
      fd.append('destino', destino === 'otro' ? 'otro' : 'registrado');
      fd.append('telefono', telefono);
      fd.append('guardar_telefono', guardar);
      fd.append('imagen', blob, nombre);

      const res = await fetch(estado.url, {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': csrfToken(),
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: fd,
      });

      let data = {};
      try {
        data = await res.json();
      } catch (parseErr) {
        data = {};
      }

      if (!res.ok || !data.ok) {
        const detalle = data.message
          || (data.errors && Object.values(data.errors).flat()[0])
          || 'No se pudo enviar la imagen del comprobante.';
        pintarEstado(detalle, false);
        btnEnviar.disabled = false;
        btnEnviar.textContent = 'Reintentar';
        estado.enviando = false;
        return;
      }

      pintarEstado(data.message || 'Imagen del comprobante enviada.', true);
      btnEnviar.textContent = 'Enviado';
      estado.enviando = false;
    } catch (err) {
      console.error(err);
      pintarEstado('No se pudo generar o enviar la imagen. Probá de nuevo.', false);
      btnEnviar.disabled = false;
      btnEnviar.textContent = 'Reintentar';
      estado.enviando = false;
    }
  });
}

function init() {
  document.querySelectorAll('[data-copy-recibo-image]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const sel = btn.getAttribute('data-target');
      const el = sel ? document.querySelector(sel) : document.getElementById('recibo-contenido');
      if (!el) return;
      copyElementAsImage(el, btn);
    });
  });
  initEnvioImagenWhatsApp();
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init);
} else {
  init();
}
