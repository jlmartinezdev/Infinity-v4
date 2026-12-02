(function () {
  var panel = document.getElementById('wa-ficha');
  if (!panel) return;

  var abierta = false;
  var clienteId = null;
  var cargando = false;
  var seq = 0;
  var observer = null;

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = text;
    return node;
  }

  function pill(texto, tono) {
    return el('span', 'wa-ficha-pill wa-ficha-' + (tono || 'muted'), texto || '');
  }

  function fila(etiqueta, valor, tono) {
    var row = el('div', 'wa-ficha-row');
    row.appendChild(el('span', 'wa-ficha-label', etiqueta));
    var strong = el('b', tono ? 'wa-ficha-' + tono : '', valor || 'Sin dato');
    if (!valor) strong.className = 'wa-ficha-muted';
    row.appendChild(strong);
    return row;
  }

  function botonCerrar() {
    var cerrar = el('button', 'wa-ficha-x');
    cerrar.type = 'button';
    cerrar.setAttribute('aria-label', 'Cerrar ficha');
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.8');
    var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('stroke-linecap', 'round');
    path.setAttribute('d', 'M6 6l12 12M18 6L6 18');
    svg.appendChild(path);
    cerrar.appendChild(svg);
    cerrar.addEventListener('click', function () { api.toggle(clienteId); });
    return cerrar;
  }

  function icono() {
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.8');
    var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('stroke-linecap', 'round');
    path.setAttribute('stroke-linejoin', 'round');
    path.setAttribute('d', 'M8 7h8M8 11h8M8 15h5M6 3h12a2 2 0 012 2v14l-4-2-4 2-4-2-4 2V5a2 2 0 012-2z');
    svg.appendChild(path);
    return svg;
  }

  function colocar() {
    var pane = document.querySelector('.wa-chat-pane');
    if (!pane || !abierta) return;
    var rect = pane.getBoundingClientRect();
    var overlay = rect.width < 760;
    document.documentElement.classList.toggle('wa-ficha-overlay', overlay);
    panel.style.top = Math.max(0, rect.top) + 'px';
    panel.style.height = Math.max(160, rect.height) + 'px';
    panel.style.width = (overlay ? Math.min(360, rect.width) : 340) + 'px';
    panel.style.right = Math.max(0, window.innerWidth - rect.right) + 'px';
  }

  function observar() {
    if (observer) return;
    var raiz = document.getElementById('whatsapp-mensajes-app');
    if (!raiz || typeof ResizeObserver === 'undefined') return;
    observer = new ResizeObserver(colocar);
    observer.observe(raiz);
  }

  function estadoVacio(mensaje) {
    panel.replaceChildren();
    var head = el('div', 'wa-ficha-head');
    var mark = el('div', 'wa-ficha-mark');
    mark.appendChild(icono());
    head.appendChild(mark);
    head.appendChild(el('p', 'wa-ficha-title', 'Ficha del cliente'));
    head.appendChild(botonCerrar());
    panel.appendChild(head);
    var body = el('div', 'wa-ficha-body');
    body.appendChild(el('p', 'wa-ficha-empty', mensaje));
    panel.appendChild(body);
  }

  function pintar(ficha) {
    panel.replaceChildren();
    var head = el('div', 'wa-ficha-head');
    var mark = el('div', 'wa-ficha-mark');
    mark.appendChild(icono());
    head.appendChild(mark);
    head.appendChild(el('p', 'wa-ficha-title', 'Ficha del cliente'));
    head.appendChild(pill(ficha.estado, ficha.estado_tono));
    head.appendChild(botonCerrar());
    panel.appendChild(head);

    var body = el('div', 'wa-ficha-body');

    var titular = el('section');
    titular.appendChild(el('h2', 'wa-ficha-kicker', 'Titular de la conexión'));
    var card = el('div', 'wa-ficha-card');
    card.appendChild(el('p', 'wa-ficha-name', ficha.nombre || 'Sin nombre'));
    card.appendChild(el('p', 'wa-ficha-sub', 'CI / RUC: ' + (ficha.cedula || 'Sin cédula')));
    var split = el('div', 'wa-ficha-split');
    var codigo = el('div');
    codigo.appendChild(el('span', 'wa-ficha-label', 'Código abonado'));
    codigo.appendChild(el('b', '', ficha.codigo || ''));
    var nodo = el('div');
    nodo.appendChild(el('span', 'wa-ficha-label', 'Nodo OLT / puerto'));
    nodo.appendChild(el('b', '', ficha.nodo_puerto || 'Sin nodo'));
    split.appendChild(codigo);
    split.appendChild(nodo);
    card.appendChild(split);
    titular.appendChild(card);
    body.appendChild(titular);

    var servicio = el('section');
    var kicker = el('h2', 'wa-ficha-kicker', 'Parámetros de servicio');
    servicio.appendChild(kicker);
    var params = el('div', 'wa-ficha-card');
    params.appendChild(fila('Plan contratado', ficha.plan));
    params.appendChild(fila(ficha.ip_label || 'IP asignada', ficha.ip));
    params.appendChild(fila('MAC / serial ONU', ficha.mac_serial));
    if (ficha.optica) {
      var optica = fila('Potencia óptica (Rx)', ficha.optica.valor + ' (' + ficha.optica.etiqueta + ')', ficha.optica.tono);
      params.appendChild(optica);
      if (ficha.optica.cuando) {
        params.appendChild(el('p', 'wa-ficha-note', 'Última medición ' + ficha.optica.cuando));
      }
    } else {
      params.appendChild(fila('Potencia óptica (Rx)', null));
    }
    servicio.appendChild(params);
    if (ficha.otros_servicios > 0) {
      servicio.appendChild(el('p', 'wa-ficha-note', 'Hay ' + ficha.otros_servicios + ' servicio' + (ficha.otros_servicios === 1 ? '' : 's') + ' vigente' + (ficha.otros_servicios === 1 ? '' : 's') + ' más. Esta ficha muestra el principal.'));
    }
    body.appendChild(servicio);

    var cuenta = el('section');
    cuenta.appendChild(el('h2', 'wa-ficha-kicker', 'Estado de cuenta'));
    var caja = el('div', 'wa-ficha-card');
    var estadoCuenta = el('div', 'wa-ficha-row');
    estadoCuenta.appendChild(el('span', 'wa-ficha-label', 'Situación'));
    estadoCuenta.appendChild(pill(ficha.cuenta, ficha.cuenta_tono));
    caja.appendChild(estadoCuenta);
    caja.appendChild(fila('Saldo pendiente', ficha.saldo, ficha.saldo_tono));
    caja.appendChild(fila('Último pago', ficha.ultimo_pago));
    cuenta.appendChild(caja);
    body.appendChild(cuenta);

    var bit = el('section');
    var bitHead = el('div', 'wa-ficha-bit');
    bitHead.appendChild(el('h2', 'wa-ficha-kicker', 'Bitácora de reclamo'));
    var ticketBtn = document.querySelector('button[title="Crear ticket sin salir"]');
    if (ticketBtn) {
      var nota = el('button', 'wa-ficha-nota', '+ Nota');
      nota.type = 'button';
      nota.addEventListener('click', function () {
        api.toggle(clienteId);
        ticketBtn.click();
      });
      bitHead.appendChild(nota);
    }
    bit.appendChild(bitHead);
    if (!ficha.bitacora || !ficha.bitacora.length) {
      bit.appendChild(el('p', 'wa-ficha-empty', 'Sin tickets recientes.'));
    } else {
      ficha.bitacora.forEach(function (item) {
        var itemCard = el('article', 'wa-ficha-card wa-ficha-item');
        var top = el('div', 'wa-ficha-bit');
        top.appendChild(el('b', '', item.autor || 'Sistema'));
        top.appendChild(el('span', 'wa-ficha-label', item.hora || ''));
        itemCard.appendChild(top);
        itemCard.appendChild(el('p', '', item.texto || ''));
        bit.appendChild(itemCard);
      });
    }
    body.appendChild(bit);
    panel.appendChild(body);

    if (ficha.detalle_url) {
      var foot = el('div', 'wa-ficha-foot');
      var link = el('a', 'wa-ficha-link', 'Abrir la ficha completa');
      link.href = ficha.detalle_url;
      link.target = '_blank';
      link.rel = 'noopener';
      foot.appendChild(link);
      panel.appendChild(foot);
    }
  }

  function cargar(id) {
    var url = (window.__WHATSAPP_MENSAJES_CONFIG__ && window.__WHATSAPP_MENSAJES_CONFIG__.urls && window.__WHATSAPP_MENSAJES_CONFIG__.urls.ficha) || '/whatsapp/ficha';
    var actual = ++seq;
    cargando = true;
    estadoVacio('Cargando ficha…');
    var pedido = url + (url.indexOf('?') === -1 ? '?' : '&') + 'cliente_id=' + encodeURIComponent(id);
    fetch(pedido, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (res) { return res.json().then(function (data) { return { ok: res.ok, data: data }; }); })
      .then(function (pack) {
        if (actual !== seq || !abierta || String(clienteId) !== String(id)) return;
        if (!pack.data || pack.data.vinculado === false) {
          estadoVacio((pack.data && pack.data.mensaje) || 'Este chat no está vinculado a un cliente.');
          return;
        }
        if (!pack.ok || !pack.data.ficha) {
          estadoVacio('No se pudo cargar la ficha. Intentá de nuevo.');
          return;
        }
        pintar(pack.data.ficha);
      })
      .catch(function () {
        if (actual !== seq) return;
        estadoVacio('No se pudo cargar la ficha. Revisá la conexión e intentá de nuevo.');
      })
      .finally(function () {
        if (actual === seq) cargando = false;
      });
  }

  function abrir() {
    abierta = true;
    panel.classList.add('is-open');
    panel.setAttribute('aria-hidden', 'false');
    document.documentElement.classList.add('wa-ficha-abierta');
    observar();
    colocar();
    if (!clienteId) {
      estadoVacio('Este chat no está vinculado a un cliente.');
      return;
    }
    cargar(clienteId);
  }

  function cerrar() {
    abierta = false;
    seq += 1;
    panel.classList.remove('is-open');
    panel.setAttribute('aria-hidden', 'true');
    document.documentElement.classList.remove('wa-ficha-abierta', 'wa-ficha-overlay');
  }

  var api = {
    toggle: function (id) {
      clienteId = id || null;
      if (abierta) cerrar();
      else abrir();
    },
    sync: function (id) {
      var siguiente = id || null;
      var cambio = String(siguiente || '') !== String(clienteId || '');
      clienteId = siguiente;
      if (!abierta || !cambio) return;
      if (!clienteId) {
        estadoVacio('Este chat no está vinculado a un cliente.');
        return;
      }
      cargar(clienteId);
    }
  };

  window.InfinityWaFicha = api;
  window.addEventListener('resize', colocar);
  window.addEventListener('scroll', colocar, true);
})();

(function () {
  var menu = document.createElement('div');
  menu.className = 'wa-chat-menu';
  menu.setAttribute('role', 'menu');
  document.body.appendChild(menu);
  var ancla = null;

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = text;
    return node;
  }

  var CATALOGO = {
    Contacto: {
      desc: 'Guardar nuevo contacto.',
      paths: ['M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2', 'M12 11a4 4 0 100-8 4 4 0 000 8']
    },
    Guardar: {
      desc: 'Guardar el nombre y vincular este número a un cliente.',
      paths: ['M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2', 'M12 11a4 4 0 100-8 4 4 0 000 8']
    },
    Ticket: {
      desc: 'Crear un ticket de soporte sin salir del chat.',
      paths: ['M4 8a2 2 0 012-2h12a2 2 0 012 2v2.2a2 2 0 000 3.6V16a2 2 0 01-2 2H6a2 2 0 01-2-2v-2.2a2 2 0 000-3.6V8z', 'M9 7.5v9']
    },
    Pedido: {
      desc: 'Crear un pedido de instalación o de servicio.',
      paths: ['M8 6h8l1 3H7l1-3z', 'M6 9h12l-1 10H7L6 9z']
    },
    'Pedido asociado': {
      desc: 'Ver solo este pedido en la lista.',
      paths: ['M8 6h8l1 3H7l1-3z', 'M6 9h12l-1 10H7L6 9z', 'M9 13h6']
    },
    Mencionar: {
      desc: 'Avisar a un compañero sobre el pedido o el cliente.',
      paths: ['M21 12a8.5 8.5 0 01-8.5 8.5c-1.2 0-2.3-.2-3.4-.7L4 21l1.2-4.6A8.5 8.5 0 1112.5 3.5 8.5 8.5 0 0121 12z', 'M9.5 10.5h.01', 'M12.5 10.5h.01', 'M15.5 10.5h.01']
    },
    Pago: {
      desc: 'Registrar un cobro.',
      paths: ['M3 7h18v10H3z', 'M3 11h18', 'M12 15.2a1.7 1.7 0 100-3.4 1.7 1.7 0 000 3.4']
    },
    Cliente: {
      desc: 'Abrir la ficha completa del cliente en otra pestaña.',
      paths: ['M14 5h5v5', 'M19 5l-8 8', 'M10 5H6a1 1 0 00-1 1v12a1 1 0 001 1h12a1 1 0 001-1v-4']
    },
    Plantilla: {
      desc: 'Enviar un mensaje con una plantilla aprobada de WhatsApp.',
      paths: ['M7 4h10a2 2 0 012 2v9l-3-2H7a2 2 0 01-2-2V6a2 2 0 012-2z', 'M8 9h8', 'M8 12h5']
    },
    'Eliminar chat': {
      desc: 'Quitar este chat de Infinity.',
      paths: ['M5 7h14', 'M9 7V5h6v2', 'M8 7l.8 12h6.4L16 7', 'M10 11v5', 'M14 11v5']
    }
  };

  function iconoMenu(paths) {
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.75');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    (paths || []).forEach(function (d) {
      var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', d);
      svg.appendChild(path);
    });
    return svg;
  }

  function pedidoIdDeEnlace(ancla) {
    var href = ancla.getAttribute('href') || '';
    try {
      var url = new URL(href, window.location.origin);
      var id = url.searchParams.get('pedido') || '';
      if (/^\d+$/.test(id)) return id;
      var partes = url.pathname.split('/');
      var indice = partes.indexOf('pedidos');
      if (indice >= 0 && /^\d+$/.test(partes[indice + 1] || '')) return partes[indice + 1];
    } catch (e) {}
    return '';
  }

  function nombreCliente(header) {
    var titulo = header.querySelector('.wa-title');
    if (!titulo || !titulo.childNodes[0]) return '';
    return String(titulo.childNodes[0].textContent || '').replace(/\s+/g, ' ').trim();
  }

  function clienteDeHeader(header) {
    var muted = header.querySelector('.wa-muted');
    var texto = muted ? String(muted.textContent || '') : '';
    var match = texto.match(/#(\d+)\s*([^·]*)/);
    if (!match) return null;
    var nombre = (match[2] || '').replace(/\s+/g, ' ').trim() || nombreCliente(header);
    return { id: match[1], nombre: nombre || 'Cliente' };
  }

  function insertarMencion(items, header, pedidoId) {
    if (!window.InfinityChat || !window.InfinityWaMencionPedido) return;
    var cliente = clienteDeHeader(header);
    if (!pedidoId && !cliente) return;
    var item = fichaAccion('Mencionar');
    if (pedidoId && cliente) item.desc = 'Avisar a un compañero sobre el pedido o el cliente.';
    else if (pedidoId) item.desc = 'Avisar a un compañero sobre el pedido #' + pedidoId + '.';
    else item.desc = 'Avisar a un compañero sobre el cliente.';
    item.run = function () {
      window.InfinityWaMencionPedido.abrir({
        pedidoId: pedidoId || '',
        clienteId: cliente ? cliente.id : '',
        clienteNombre: cliente ? cliente.nombre : ''
      });
    };
    var despues = -1;
    for (var i = 0; i < items.length; i += 1) {
      if (items[i].label === 'Pedido asociado' || items[i].label === 'Pedido') despues = i;
    }
    items.splice(despues + 1, 0, item);
  }

  function fichaAccion(label, extra) {
    var ficha = CATALOGO[label] || {};
    var titulo = (extra || '').replace(/\s+/g, ' ').trim();
    return {
      label: label,
      desc: ficha.desc || (titulo && titulo !== label ? titulo : ''),
      paths: ficha.paths || ['M12 6v12', 'M6 12h12']
    };
  }

  function acciones(header) {
    var items = [];
    header.querySelectorAll('.wa-chip, a.wa-accent').forEach(function (node) {
      var label = (node.textContent || '').replace(/\s+/g, ' ').trim();
      if (!label) return;
      var item = fichaAccion(label, node.getAttribute('title'));
      item.disabled = !!node.disabled;
      item.run = function () { node.click(); };
      items.push(item);
    });
    var pedidoId = '';
    var pedido = header.querySelector('[data-pedido-menu]');
    if (pedido && !pedido.hidden) {
      var itemPedido = fichaAccion('Pedido asociado', pedido.getAttribute('title'));
      var detallePedido = (pedido.getAttribute('title') || '').replace(/\s+/g, ' ').trim();
      if (detallePedido) itemPedido.desc = detallePedido;
      itemPedido.run = function () { pedido.click(); };
      var despuesDeCrear = -1;
      for (var i = 0; i < items.length; i += 1) {
        if (items[i].label === 'Pedido') despuesDeCrear = i;
      }
      items.splice(despuesDeCrear + 1, 0, itemPedido);
      pedidoId = pedidoIdDeEnlace(pedido);
    }
    insertarMencion(items, header, pedidoId);
    var borrar = header.querySelector('button[title^="Eliminar chat"]');
    if (borrar) {
      var itemBorrar = fichaAccion('Eliminar chat', borrar.getAttribute('title'));
      itemBorrar.danger = true;
      itemBorrar.disabled = !!borrar.disabled;
      itemBorrar.run = function () { borrar.click(); };
      items.push(itemBorrar);
    }
    return items;
  }

  function cerrar() {
    menu.classList.remove('is-open');
    menu.replaceChildren();
    document.documentElement.classList.remove('wa-menu-abierto');
    if (ancla) ancla.setAttribute('aria-expanded', 'false');
    ancla = null;
  }

  function colocar() {
    if (!ancla || !menu.classList.contains('is-open')) return;
    var rect = ancla.getBoundingClientRect();
    var ancho = menu.offsetWidth || 320;
    var alto = menu.offsetHeight || 40;
    var left = Math.max(8, Math.min(rect.left, window.innerWidth - ancho - 8));
    var top = rect.bottom + 6;
    if (top + alto > window.innerHeight - 8) top = Math.max(8, rect.top - alto - 6);
    menu.style.left = left + 'px';
    menu.style.top = top + 'px';
  }

  function abrir(boton) {
    var header = boton.closest('header');
    if (!header) return;
    var items = acciones(header);
    menu.replaceChildren();
    if (!items.length) {
      menu.appendChild(el('button', '', 'Sin acciones para este chat'));
      menu.lastChild.disabled = true;
    }
    items.forEach(function (item) {
      if (item.danger) menu.appendChild(el('div', 'wa-chat-menu-sep'));
      var btn = el('button', item.danger ? 'wa-chat-menu-item wa-chat-menu-danger' : 'wa-chat-menu-item');
      btn.type = 'button';
      btn.setAttribute('role', 'menuitem');
      btn.disabled = item.disabled;
      var ico = el('span', 'wa-chat-menu-ico');
      ico.appendChild(iconoMenu(item.paths));
      var copy = el('span', 'wa-chat-menu-copy');
      copy.appendChild(el('span', 'wa-chat-menu-label', item.label));
      if (item.desc) copy.appendChild(el('span', 'wa-chat-menu-desc', item.desc));
      btn.appendChild(ico);
      btn.appendChild(copy);
      btn.addEventListener('click', function () {
        cerrar();
        item.run();
      });
      menu.appendChild(btn);
    });
    ancla = boton;
    boton.setAttribute('aria-expanded', 'true');
    menu.classList.add('is-open');
    document.documentElement.classList.add('wa-menu-abierto');
    colocar();
    requestAnimationFrame(colocar);
  }

  window.InfinityWaMenu = {
    toggle: function (boton) {
      if (!boton) return;
      if (ancla === boton) cerrar();
      else abrir(boton);
    }
  };

  document.addEventListener('click', function (ev) {
    if (!ancla) return;
    if (menu.contains(ev.target) || ancla.contains(ev.target)) return;
    cerrar();
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') cerrar();
  });
  window.addEventListener('resize', colocar);
  window.addEventListener('scroll', colocar, true);
})();

(function () {
  var capa = null;
  var contexto = null;
  var tema = null;
  var staff = [];
  var staffCargado = false;
  var elegido = null;
  var enviando = false;

  function nodo(tag, className, text) {
    var el = document.createElement(tag);
    if (className) el.className = className;
    if (text != null) el.textContent = text;
    return el;
  }

  function asegurar() {
    if (capa) return capa;
    capa = nodo('div', 'wa-mencion');
    capa.hidden = true;
    capa.setAttribute('role', 'dialog');
    capa.setAttribute('aria-modal', 'true');
    capa.setAttribute('aria-labelledby', 'wa-mencion-titulo');
    var panel = nodo('div', 'wa-mencion-panel');
    var head = nodo('div', 'wa-mencion-head');
    var titulos = nodo('div');
    var h2 = nodo('h2', '', 'Mencionar');
    h2.id = 'wa-mencion-titulo';
    titulos.appendChild(h2);
    titulos.appendChild(nodo('p', 'wa-mencion-sub'));
    head.appendChild(titulos);
    var cerrarBtn = nodo('button', 'wa-mencion-sec', 'Cerrar');
    cerrarBtn.type = 'button';
    cerrarBtn.addEventListener('click', cerrar);
    head.appendChild(cerrarBtn);
    panel.appendChild(head);

    var pasoQue = nodo('div', 'wa-mencion-cuerpo');
    pasoQue.dataset.paso = 'que';
    pasoQue.hidden = true;
    pasoQue.appendChild(nodo('div', 'wa-mencion-lista'));
    pasoQue.lastChild.dataset.opciones = '1';
    panel.appendChild(pasoQue);

    var pasoStaff = nodo('div', 'wa-mencion-cuerpo');
    pasoStaff.dataset.paso = 'staff';
    var volverTema = nodo('button', 'wa-mencion-sec', 'Elegir pedido o cliente');
    volverTema.type = 'button';
    volverTema.dataset.volverTema = '1';
    volverTema.hidden = true;
    volverTema.addEventListener('click', function () {
      tema = null;
      parte('#wa-mencion-titulo').textContent = 'Mencionar';
      parte('.wa-mencion-sub').textContent = 'Elegí si el mensaje menciona el pedido o el cliente.';
      pintarOpciones();
      mostrar('que');
    });
    pasoStaff.appendChild(volverTema);
    var buscar = nodo('input', 'wa-mencion-buscar');
    buscar.type = 'search';
    buscar.placeholder = 'Buscar compañero';
    buscar.setAttribute('aria-label', 'Buscar compañero');
    buscar.addEventListener('input', pintarStaff);
    pasoStaff.appendChild(buscar);
    var listaStaff = nodo('div', 'wa-mencion-lista');
    listaStaff.dataset.staff = '1';
    pasoStaff.appendChild(listaStaff);
    panel.appendChild(pasoStaff);

    var pasoMensaje = nodo('div', 'wa-mencion-cuerpo');
    pasoMensaje.dataset.paso = 'mensaje';
    pasoMensaje.hidden = true;
    var volver = nodo('button', 'wa-mencion-sec', 'Elegir otro compañero');
    volver.type = 'button';
    volver.addEventListener('click', function () { mostrar('staff'); });
    pasoMensaje.appendChild(volver);
    pasoMensaje.appendChild(nodo('p', 'wa-mencion-chip'));
    var texto = nodo('textarea', 'wa-mencion-texto');
    texto.maxLength = 3900;
    texto.placeholder = 'Escribe el mensaje';
    texto.setAttribute('aria-label', 'Mensaje para el chat interno');
    pasoMensaje.appendChild(texto);
    pasoMensaje.appendChild(nodo('p', 'wa-mencion-error'));
    var enviar = nodo('button', 'wa-mencion-enviar', 'Enviar al chat interno');
    enviar.type = 'button';
    enviar.addEventListener('click', enviarMensaje);
    pasoMensaje.appendChild(enviar);
    panel.appendChild(pasoMensaje);

    var pasoOk = nodo('div', 'wa-mencion-cuerpo');
    pasoOk.dataset.paso = 'ok';
    pasoOk.hidden = true;
    pasoOk.appendChild(nodo('p', 'wa-mencion-ok'));
    var abrir = nodo('a', 'wa-mencion-enviar', 'Abrir el chat interno');
    abrir.target = '_blank';
    abrir.rel = 'noopener';
    pasoOk.appendChild(abrir);
    panel.appendChild(pasoOk);

    capa.appendChild(panel);
    capa.addEventListener('mousedown', function (ev) {
      if (ev.target === capa) cerrar();
    });
    document.body.appendChild(capa);
    return capa;
  }

  function parte(selector) {
    return asegurar().querySelector(selector);
  }

  function mostrar(paso) {
    asegurar().querySelectorAll('[data-paso]').forEach(function (bloque) {
      bloque.hidden = bloque.dataset.paso !== paso;
    });
    var volverTema = parte('[data-volver-tema]');
    if (volverTema) volverTema.hidden = !(paso === 'staff' && contexto && contexto.pedido && contexto.cliente);
    if (paso === 'staff') {
      var buscar = parte('.wa-mencion-buscar');
      buscar.focus();
    }
    if (paso === 'mensaje') {
      parte('.wa-mencion-texto').focus();
    }
  }

  function pintarStaff() {
    var q = (parte('.wa-mencion-buscar').value || '').trim().toLowerCase();
    var lista = parte('[data-staff]');
    lista.replaceChildren();
    var visibles = staff.filter(function (persona) {
      var texto = ((persona.name || '') + ' ' + (persona.cargo || '')).toLowerCase();
      return !q || texto.indexOf(q) !== -1;
    });
    if (!staffCargado) {
      lista.appendChild(nodo('p', 'wa-mencion-vacio', 'Cargando compañeros…'));
      return;
    }
    if (!staff.length) {
      lista.appendChild(nodo('p', 'wa-mencion-vacio', 'No hay compañeros para mencionar.'));
      return;
    }
    if (!visibles.length) {
      lista.appendChild(nodo('p', 'wa-mencion-vacio', 'Ningún compañero coincide.'));
      return;
    }
    visibles.forEach(function (persona) {
      var btn = nodo('button');
      btn.type = 'button';
      btn.appendChild(nodo('b', '', persona.name || 'Staff'));
      if (persona.cargo) btn.appendChild(nodo('span', '', persona.cargo));
      if (elegido && Number(elegido.usuario_id) === Number(persona.usuario_id)) btn.classList.add('is-on');
      btn.addEventListener('click', function () {
        elegido = persona;
        parte('.wa-mencion-chip').textContent = textoChip(persona);
        parte('.wa-mencion-error').textContent = '';
        mostrar('mensaje');
      });
      lista.appendChild(btn);
    });
  }

  function csrf() {
    return (window.InfinityChat && window.InfinityChat.csrf) || '';
  }

  function postJson(url, body) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrf(),
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify(body)
    }).then(function (respuesta) {
      return respuesta.json().catch(function () { return {}; }).then(function (data) {
        if (!respuesta.ok) {
          var detalle = data && data.errors ? Object.values(data.errors)[0] : null;
          throw new Error((detalle && detalle[0]) || (data && data.message) || 'No se pudo enviar el mensaje.');
        }
        return data;
      });
    });
  }

  function etiqueta(nombre) {
    return String(nombre || 'Cliente').replace(/[\]|@#\r\n]+/g, ' ').replace(/\s+/g, ' ').trim() || 'Cliente';
  }

  function marcaMencion() {
    if (tema === 'cliente' && contexto && contexto.cliente) {
      return '@[cliente:' + contexto.cliente.id + '|' + etiqueta(contexto.cliente.nombre) + ']';
    }
    return '@[pedido:' + contexto.pedido.id + '|Pedido #' + contexto.pedido.id + ']';
  }

  function textoChip(persona) {
    var quien = (persona && persona.name) || 'Staff';
    if (tema === 'cliente' && contexto.cliente) {
      return 'Para ' + quien + '. El mensaje menciona a ' + etiqueta(contexto.cliente.nombre) + '.';
    }
    return 'Para ' + quien + '. El mensaje menciona el pedido #' + contexto.pedido.id + '.';
  }

  function pintarOpciones() {
    var lista = parte('[data-opciones]');
    lista.replaceChildren();
    if (contexto.pedido) {
      var pedidoBtn = nodo('button');
      pedidoBtn.type = 'button';
      pedidoBtn.appendChild(nodo('b', '', 'Pedido #' + contexto.pedido.id));
      pedidoBtn.appendChild(nodo('span', '', 'Mencionar el pedido en el chat interno.'));
      pedidoBtn.addEventListener('click', function () { elegirTema('pedido'); });
      lista.appendChild(pedidoBtn);
    }
    if (contexto.cliente) {
      var clienteBtn = nodo('button');
      clienteBtn.type = 'button';
      clienteBtn.appendChild(nodo('b', '', contexto.cliente.nombre || 'Cliente'));
      clienteBtn.appendChild(nodo('span', '', 'Mencionar al cliente #' + contexto.cliente.id + '.'));
      clienteBtn.addEventListener('click', function () { elegirTema('cliente'); });
      lista.appendChild(clienteBtn);
    }
  }

  function elegirTema(valor) {
    tema = valor;
    parte('#wa-mencion-titulo').textContent = valor === 'cliente' ? 'Mencionar cliente' : 'Mencionar pedido #' + contexto.pedido.id;
    parte('.wa-mencion-sub').textContent = valor === 'cliente'
      ? (contexto.cliente.nombre || 'Cliente')
      : ((contexto.cliente && contexto.cliente.nombre) || 'Chat interno');
    mostrar('staff');
  }

  function cuerpoMensaje() {
    var nota = (parte('.wa-mencion-texto').value || '').trim();
    var marca = marcaMencion();
    return nota ? marca + '\n' + nota : marca;
  }

  function enviarMensaje() {
    if (!contexto || !tema || !elegido || enviando) return;
    var nota = (parte('.wa-mencion-texto').value || '').trim();
    var error = parte('.wa-mencion-error');
    if (!nota) {
      error.textContent = 'Escribe el mensaje.';
      parte('.wa-mencion-texto').focus();
      return;
    }
    enviando = true;
    var boton = parte('.wa-mencion-enviar');
    boton.disabled = true;
    error.textContent = '';
    postJson('/chat/directos', { usuario_id: elegido.usuario_id })
      .then(function (data) {
        var id = data && data.conversacion && data.conversacion.id;
        if (!id) throw new Error('No se abrió el chat interno.');
        return postJson('/chat/conversaciones/' + id + '/mensajes', { cuerpo: cuerpoMensaje() })
          .then(function () { return id; });
      })
      .then(function (id) {
        var nombre = elegido.name || 'tu compañero';
        parte('.wa-mencion-ok').textContent = 'Mensaje enviado a ' + nombre + '.';
        var abrir = parte('.wa-mencion-cuerpo[data-paso="ok"] a');
        var base = (window.InfinityChat && window.InfinityChat.chatUrl) || '/chat';
        abrir.href = base + (base.indexOf('?') === -1 ? '?' : '&') + 'c=' + id;
        mostrar('ok');
      })
      .catch(function (err) {
        error.textContent = err && err.message ? err.message : 'No se pudo enviar el mensaje.';
      })
      .then(function () {
        enviando = false;
        boton.disabled = false;
      });
  }

  function cerrar() {
    if (!capa) return;
    capa.hidden = true;
    contexto = null;
    tema = null;
    elegido = null;
    enviando = false;
  }

  function abrir(datos) {
    var pedidoId = datos && /^\d+$/.test(String(datos.pedidoId || '')) ? String(datos.pedidoId) : '';
    var clienteId = datos && /^\d+$/.test(String(datos.clienteId || '')) ? String(datos.clienteId) : '';
    if (!pedidoId && !clienteId) return;
    contexto = {
      pedido: pedidoId ? { id: pedidoId } : null,
      cliente: clienteId ? { id: clienteId, nombre: (datos.clienteNombre || 'Cliente') } : null
    };
    tema = pedidoId && !clienteId ? 'pedido' : (!pedidoId && clienteId ? 'cliente' : null);
    elegido = null;
    enviando = false;
    asegurar();
    parte('#wa-mencion-titulo').textContent = tema === 'cliente'
      ? 'Mencionar cliente'
      : (tema === 'pedido' ? 'Mencionar pedido #' + pedidoId : 'Mencionar');
    parte('.wa-mencion-sub').textContent = tema
      ? ((contexto.cliente && contexto.cliente.nombre) || 'Chat interno')
      : 'Elegí si el mensaje menciona el pedido o el cliente.';
    parte('.wa-mencion-buscar').value = '';
    parte('.wa-mencion-texto').value = '';
    parte('.wa-mencion-error').textContent = '';
    parte('.wa-mencion-enviar').disabled = false;
    capa.hidden = false;
    if (tema) mostrar('staff');
    else {
      pintarOpciones();
      mostrar('que');
    }
    pintarStaff();
    if (staffCargado) return;
    fetch('/chat/usuarios', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (respuesta) {
      return respuesta.json().then(function (data) {
        if (!respuesta.ok) throw new Error((data && data.message) || 'No se pudo cargar el personal.');
        return data;
      });
    }).then(function (data) {
      staff = (data && data.usuarios) || [];
      staffCargado = true;
      if (!capa.hidden && contexto) pintarStaff();
    }).catch(function (err) {
      var lista = parte('[data-staff]');
      lista.replaceChildren();
      lista.appendChild(nodo('p', 'wa-mencion-error', err && err.message ? err.message : 'No se pudo cargar el personal.'));
    });
  }

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && capa && !capa.hidden) {
      ev.stopPropagation();
      cerrar();
    }
  }, true);

  window.InfinityWaMencionPedido = { abrir: abrir, cerrar: cerrar };
})();

(function () {
  var opciones = {
    folder: 'svg',
    ext: '.svg',
    className: 'wa-emoji'
  };
  var pendiente = false;

  function parsear(root) {
    if (!window.twemoji || !root) return;
    window.twemoji.parse(root, opciones);
  }

  function arrancar() {
    var root = document.querySelector('.wa-app');
    if (!root || !window.twemoji) return false;
    parsear(root);
    new MutationObserver(function () {
      if (pendiente) return;
      pendiente = true;
      requestAnimationFrame(function () {
        pendiente = false;
        parsear(root);
      });
    }).observe(root, { childList: true, subtree: true, characterData: true });
    return true;
  }

  if (arrancar()) return;
  var intentos = 0;
  var timer = setInterval(function () {
    intentos += 1;
    if (arrancar() || intentos > 40) clearInterval(timer);
  }, 250);
})();
