(function () {
    function texto(nombre, ticket, asunto) {
        return 'Hola ' + nombre + '.\n\nLe escribimos de Interplus para retomar la conversación de su solicitud #' + ticket + ' sobre ' + asunto + '. Puede responder este mensaje y continuamos por aquí.';
    }

    function campo(label, value, max) {
        var wrap = document.createElement('label');
        wrap.className = 'block';
        var span = document.createElement('span');
        span.className = 'wa-muted mb-1 block text-[11px]';
        span.textContent = label;
        var input = document.createElement('input');
        input.type = 'text';
        input.maxLength = max;
        input.value = value;
        input.className = 'wa-input w-full rounded-lg border-0 px-3 py-2 text-sm';
        wrap.appendChild(span);
        wrap.appendChild(input);
        return { wrap: wrap, input: input };
    }

    function vm() {
        var el = document.getElementById('whatsapp-mensajes-app');
        var app = el && el.__vue_app__;
        return app && app._instance ? app._instance.proxy : null;
    }

    function datos(nodo) {
        if (nodo && nodo.dataset && nodo.dataset.plantilla) return nodo.dataset;
        var href = nodo && nodo.getAttribute ? nodo.getAttribute('href') : '';
        var url = new URL(href || window.location.href, window.location.origin);
        var partes = (url.searchParams.get('params') || '').split('\n');
        return {
            tel: url.searchParams.get('telefono') || '',
            plantilla: url.searchParams.get('plantilla') || 'ticket_seguimiento_v2',
            lang: 'es',
            nombre: partes[0] || 'cliente',
            ticket: partes[1] || '',
            asunto: partes[2] || 'soporte',
        };
    }

    function abrir(nodo) {
        if (document.getElementById('wa-modal-caso')) return;
        var d = datos(nodo);
        var nombre = campo('Nombre', d.nombre || 'cliente', 80);
        var ticket = campo('Número de ticket', d.ticket || '', 12);
        var asunto = campo('Asunto', d.asunto || 'soporte', 80);
        var vista = document.createElement('p');
        vista.className = 'wa-muted whitespace-pre-wrap rounded-lg px-3 py-2 text-xs';
        var error = document.createElement('p');
        error.className = 'text-sm text-rose-300';
        error.hidden = true;

        function refrescar() {
            vista.textContent = texto(
                nombre.input.value.trim() || 'cliente',
                ticket.input.value.replace(/\D+/g, '') || '0',
                asunto.input.value.replace(/\s+/g, ' ').trim() || 'soporte'
            );
        }
        nombre.input.addEventListener('input', refrescar);
        ticket.input.addEventListener('input', refrescar);
        asunto.input.addEventListener('input', refrescar);
        refrescar();

        var root = document.createElement('div');
        root.id = 'wa-modal-caso';
        root.className = 'fixed inset-0 z-[80] flex items-center justify-center bg-black/55 p-3';
        var panel = document.createElement('div');
        panel.className = 'wa-app w-full max-w-md overflow-hidden rounded-xl border shadow-2xl';
        panel.innerHTML = '<div class="wa-header flex items-center justify-between border-b px-4 py-3"><div><p class="wa-title text-sm font-semibold">Retomar caso</p><p class="wa-muted text-xs">Revisá los datos y enviá la plantilla para abrir la ventana de 24 h.</p></div></div>';
        var cerrar = document.createElement('button');
        cerrar.type = 'button';
        cerrar.className = 'wa-icon-btn rounded-full px-2 py-1 text-sm';
        cerrar.textContent = 'Cerrar';
        panel.querySelector('.wa-header').appendChild(cerrar);

        var body = document.createElement('div');
        body.className = 'space-y-3 px-4 py-4';
        body.appendChild(nombre.wrap);
        body.appendChild(ticket.wrap);
        body.appendChild(asunto.wrap);
        body.appendChild(vista);
        body.appendChild(error);
        panel.appendChild(body);

        var footer = document.createElement('div');
        footer.className = 'wa-composer flex justify-end gap-2 border-t px-4 py-3';
        var cancelar = document.createElement('button');
        cancelar.type = 'button';
        cancelar.className = 'wa-chip rounded-lg px-3 py-1.5 text-xs';
        cancelar.textContent = 'Cancelar';
        var enviar = document.createElement('button');
        enviar.type = 'button';
        enviar.className = 'wa-chip wa-chip-on rounded-lg px-3 py-1.5 text-xs font-semibold disabled:opacity-50';
        enviar.textContent = 'Enviar';
        footer.appendChild(cancelar);
        footer.appendChild(enviar);
        panel.appendChild(footer);
        root.appendChild(panel);
        document.body.appendChild(root);

        var enviando = false;
        function close() {
            if (enviando) return;
            root.remove();
        }
        cerrar.addEventListener('click', close);
        cancelar.addEventListener('click', close);
        root.addEventListener('mousedown', function (ev) {
            if (ev.target === root) close();
        });

        enviar.addEventListener('click', function () {
            if (enviando) return;
            var nombreVal = nombre.input.value.trim().slice(0, 80);
            var ticketVal = ticket.input.value.replace(/\D+/g, '').slice(0, 12);
            var asuntoVal = asunto.input.value.replace(/\s+/g, ' ').trim().slice(0, 80);
            if (!nombreVal || !ticketVal || !asuntoVal) {
                error.hidden = false;
                error.textContent = 'Completá el nombre, el número y el asunto.';
                return;
            }
            var cfg = window.__WHATSAPP_MENSAJES_CONFIG__ || {};
            var url = cfg.urls && cfg.urls.enviar;
            if (!window.axios || !url) {
                error.hidden = false;
                error.textContent = 'No se pudo enviar la plantilla.';
                return;
            }
            enviando = true;
            enviar.disabled = true;
            enviar.textContent = 'Enviando…';
            error.hidden = true;
            window.axios.post(url, {
                telefono: d.tel || '',
                modo: 'plantilla',
                plantilla: d.plantilla || 'ticket_seguimiento_v2',
                lang: d.lang || 'es',
                params: [nombreVal, ticketVal, asuntoVal].join('\n'),
            }, { headers: { Accept: 'application/json' } }).then(function (res) {
                enviando = false;
                close();
                var chat = vm();
                var mensaje = res.data && res.data.mensaje;
                if (chat && mensaje && chat.mergeMensajes) {
                    chat.mergeMensajes([mensaje]);
                    chat.ultimoId = Math.max(chat.ultimoId || 0, mensaje.id);
                    chat.$nextTick(function () { chat.scrollHilo && chat.scrollHilo(true); });
                    chat.showToast && chat.showToast('Plantilla enviada', true);
                    chat.cargarConversaciones && chat.cargarConversaciones(true);
                } else {
                    window.location.href = '/whatsapp/mensajes?tel=' + encodeURIComponent(d.tel || '');
                }
            }).catch(function (err) {
                enviando = false;
                enviar.disabled = false;
                enviar.textContent = 'Enviar';
                var data = err.response && err.response.data;
                error.hidden = false;
                error.textContent = (data && (data.error || data.message)) || 'No se pudo enviar la plantilla.';
                var chat = vm();
                if (chat && data && data.mensaje && chat.mergeMensajes) {
                    chat.mergeMensajes([data.mensaje]);
                }
            });
        });
        nombre.input.focus();
    }

    function esRetomar(nodo) {
        if (!nodo) return false;
        if (nodo.matches && nodo.matches('[data-retomar-caso]')) return true;
        var texto = (nodo.textContent || '').replace(/\s+/g, ' ').trim();
        return nodo.tagName === 'A' && texto.indexOf('Retomar caso') === 0;
    }

    function marcar() {
        document.querySelectorAll('.wa-warn a').forEach(function (a) {
            if (!esRetomar(a) || a.classList.contains('wa-caso-btn')) return;
            a.classList.add('wa-chip', 'wa-chip-on', 'wa-caso-btn');
        });
    }

    var estilo = document.createElement('style');
    estilo.textContent = '.wa-warn{display:flex;flex-wrap:wrap;align-items:center;gap:8px}.wa-warn a.wa-caso-btn{text-decoration:none;border-radius:.5rem;padding:.25rem .65rem;font-size:0}.wa-warn a.wa-caso-btn::after{content:"Retomar caso";font-size:12px}';
    document.head.appendChild(estilo);

    document.addEventListener('click', function (ev) {
        var nodo = ev.target && ev.target.closest ? ev.target.closest('[data-retomar-caso], a') : null;
        if (!esRetomar(nodo)) return;
        ev.preventDefault();
        abrir(nodo);
    });

    var raiz = document.getElementById('whatsapp-mensajes-app');
    if (raiz && window.MutationObserver) {
        new MutationObserver(marcar).observe(raiz, { subtree: true, childList: true });
    }
    marcar();
})();
