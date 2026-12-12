(function () {
    function telefono() {
        var chat = window.__waChat;
        if (chat && chat.telActivo) return String(chat.telActivo);
        return new URL(window.location.href).searchParams.get('tel') || '';
    }

    function cerrar() {
        var root = document.getElementById('wa-modal-recurso');
        if (root) root.remove();
    }

    function preview(recurso) {
        if (recurso.tipo === 'image') {
            var img = document.createElement('img');
            img.src = recurso.url;
            img.alt = '';
            img.className = 'h-full w-full object-cover';
            return img;
        }
        if (recurso.tipo === 'video') {
            var video = document.createElement('video');
            video.src = recurso.url;
            video.muted = true;
            video.preload = 'metadata';
            video.className = 'h-full w-full object-cover';
            return video;
        }
        var audioWrap = document.createElement('div');
        audioWrap.className = 'flex h-full items-center justify-center px-2 text-[11px] font-semibold uppercase tracking-wide text-emerald-300';
        audioWrap.textContent = 'Audio';
        return audioWrap;
    }

    function abrir() {
        if (document.getElementById('wa-modal-recurso')) return;
        var tel = telefono();
        var root = document.createElement('div');
        root.id = 'wa-modal-recurso';
        root.className = 'fixed inset-0 z-[80] flex items-center justify-center bg-black/55 p-3';
        var panel = document.createElement('div');
        panel.className = 'wa-app flex max-h-[86vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl border shadow-2xl';
        panel.innerHTML = '<div class="wa-header flex items-center justify-between gap-3 border-b px-4 py-3"><div><p class="wa-title text-sm font-semibold">Recursos</p><p class="wa-muted text-xs">Elegí una foto, un video o un audio para este chat.</p></div><div class="flex items-center gap-2"><a href="/whatsapp/recursos" class="wa-accent text-xs font-semibold">Administrar</a></div></div>';
        var cerrarBtn = document.createElement('button');
        cerrarBtn.type = 'button';
        cerrarBtn.className = 'wa-icon-btn rounded-full px-2 py-1 text-sm';
        cerrarBtn.textContent = 'Cerrar';
        panel.querySelector('.wa-header div:last-child').appendChild(cerrarBtn);

        var filtros = document.createElement('div');
        filtros.className = 'flex gap-2 px-4 pt-3';
        var tipoActivo = '';
        var grilla = document.createElement('div');
        grilla.className = 'grid min-h-0 flex-1 grid-cols-2 gap-2 overflow-y-auto px-4 py-3 sm:grid-cols-3 md:grid-cols-4';
        var elegido = null;
        var error = document.createElement('p');
        error.className = 'px-4 text-sm text-rose-300';
        error.hidden = true;

        function pintarFiltros() {
            filtros.innerHTML = '';
            [['', 'Todos'], ['image', 'Fotos'], ['video', 'Videos'], ['audio', 'Audios']].forEach(function (par) {
                var b = document.createElement('button');
                b.type = 'button';
                b.textContent = par[1];
                b.className = 'rounded-full px-3 py-1 text-xs font-semibold ' + (tipoActivo === par[0] ? 'wa-chip wa-chip-on' : 'wa-chip');
                b.addEventListener('click', function () {
                    tipoActivo = par[0];
                    pintarFiltros();
                    cargar();
                });
                filtros.appendChild(b);
            });
        }

        function cargar() {
            elegido = null;
            enviar.disabled = true;
            grilla.innerHTML = '<p class="wa-muted col-span-full py-8 text-center text-sm">Cargando…</p>';
            var url = '/whatsapp/recursos.json' + (tipoActivo ? ('?tipo=' + encodeURIComponent(tipoActivo)) : '');
            window.axios.get(url, { headers: { Accept: 'application/json' } }).then(function (res) {
                var lista = (res.data && res.data.recursos) || [];
                grilla.innerHTML = '';
                if (!lista.length) {
                    grilla.innerHTML = '<p class="wa-muted col-span-full py-8 text-center text-sm">No hay recursos en esta lista.</p>';
                    return;
                }
                lista.forEach(function (recurso) {
                    var card = document.createElement('button');
                    card.type = 'button';
                    card.className = 'overflow-hidden rounded-lg border border-white/10 text-left';
                    var media = document.createElement('div');
                    media.className = 'aspect-square bg-black/20';
                    media.appendChild(preview(recurso));
                    var pie = document.createElement('div');
                    pie.className = 'px-2 py-1.5';
                    pie.innerHTML = '<p class="truncate text-xs font-medium"></p><p class="wa-muted text-[10px]"></p>';
                    pie.querySelector('p').textContent = recurso.nombre;
                    pie.querySelector('p:last-child').textContent = recurso.etiqueta + ' · ' + recurso.tamanio;
                    card.appendChild(media);
                    card.appendChild(pie);
                    card.addEventListener('click', function () {
                        elegido = recurso;
                        grilla.querySelectorAll('button').forEach(function (otro) {
                            otro.classList.remove('ring-2', 'ring-emerald-400');
                        });
                        card.classList.add('ring-2', 'ring-emerald-400');
                        enviar.disabled = false;
                        error.hidden = true;
                    });
                    grilla.appendChild(card);
                });
            }).catch(function () {
                grilla.innerHTML = '<p class="col-span-full py-8 text-center text-sm text-rose-300">No se pudo cargar la lista.</p>';
            });
        }

        var caption = document.createElement('input');
        caption.type = 'text';
        caption.maxLength = 1024;
        caption.placeholder = 'Pie de foto / mensaje (opcional)';
        caption.className = 'wa-input mx-4 mb-3 rounded-lg border-0 px-3 py-2 text-sm';
        var chat = window.__waChat;
        if (chat && chat.texto) caption.value = String(chat.texto).trim();

        var footer = document.createElement('div');
        footer.className = 'wa-composer flex items-center justify-end gap-2 border-t px-4 py-3';
        var cancelar = document.createElement('button');
        cancelar.type = 'button';
        cancelar.className = 'wa-chip rounded-lg px-3 py-1.5 text-xs';
        cancelar.textContent = 'Cancelar';
        var enviar = document.createElement('button');
        enviar.type = 'button';
        enviar.disabled = true;
        enviar.className = 'wa-chip wa-chip-on rounded-lg px-3 py-1.5 text-xs font-semibold disabled:opacity-50';
        enviar.textContent = 'Enviar';
        footer.appendChild(cancelar);
        footer.appendChild(enviar);

        panel.appendChild(filtros);
        panel.appendChild(grilla);
        panel.appendChild(error);
        panel.appendChild(caption);
        panel.appendChild(footer);
        root.appendChild(panel);
        document.body.appendChild(root);
        pintarFiltros();
        cargar();

        function close() {
            if (enviar.disabled && enviar.textContent === 'Enviando…') return;
            root.remove();
        }
        cerrarBtn.addEventListener('click', close);
        cancelar.addEventListener('click', close);
        root.addEventListener('mousedown', function (ev) {
            if (ev.target === root) close();
        });

        enviar.addEventListener('click', function () {
            if (!elegido || enviar.textContent === 'Enviando…') return;
            if (!tel) {
                error.hidden = false;
                error.textContent = 'Abrí un chat para enviar el recurso.';
                return;
            }
            enviar.disabled = true;
            enviar.textContent = 'Enviando…';
            error.hidden = true;
            var texto = caption.value.trim();
            window.axios.post('/whatsapp/recursos/' + elegido.id + '/enviar', {
                telefono: tel,
                caption: texto,
            }, { headers: { Accept: 'application/json' } }).then(function (res) {
                var mensaje = res.data && res.data.mensaje;
                var actual = window.__waChat;
                if (actual && mensaje && actual.mergeMensajes) {
                    actual.mergeMensajes([mensaje]);
                    actual.ultimoId = Math.max(actual.ultimoId || 0, mensaje.id);
                    if (texto && String(actual.texto || '').trim() === texto) actual.texto = '';
                    actual.$nextTick(function () {
                        actual.scrollHilo && actual.scrollHilo(true);
                    });
                    actual.showToast && actual.showToast('Recurso enviado', true);
                    actual.cargarConversaciones && actual.cargarConversaciones(true);
                }
                enviar.textContent = 'Enviar';
                root.remove();
                if (!actual || !mensaje) {
                    window.location.href = '/whatsapp/mensajes?tel=' + encodeURIComponent(tel);
                }
            }).catch(function (err) {
                enviar.disabled = false;
                enviar.textContent = 'Enviar';
                var data = err.response && err.response.data;
                error.hidden = false;
                error.textContent = (data && data.error) || 'No se pudo enviar el recurso.';
                var actual = window.__waChat;
                if (actual && data && data.mensaje && actual.mergeMensajes) {
                    actual.mergeMensajes([data.mensaje]);
                }
            });
        });
    }

    document.addEventListener('click', function (ev) {
        var btn = ev.target && ev.target.closest ? ev.target.closest('[data-wa-recurso]') : null;
        if (!btn || btn.disabled) return;
        ev.preventDefault();
        abrir();
    });
})();
