(function () {
  var cfg = window.INTERPLUS_VENTA || {};
  var api = String(cfg.api || "").replace(/\/$/, "");
  var clave = "hotspot_venta_token";
  var claveDesde = "hotspot_venta_desde";
  var claveEspera = "hotspot_venta_esperando";
  var claveWa = "hotspot_venta_whatsapp";
  var VIGENCIA_MS = 20 * 60 * 1000;
  var cajaPlanes = document.getElementById("planes");
  var cajaCatalogo = document.getElementById("catalogo");
  var cajaEstado = document.getElementById("estado");
  var cajaEspera = document.getElementById("espera");
  var cajaCred = document.getElementById("credenciales");
  var cajaWa = document.getElementById("dato-wa");
  var formWa = document.getElementById("form-wa");
  var inputWa = document.getElementById("whatsapp");
  var textoWa = document.getElementById("wa-plan");
  var planElegido = null;
  var botonElegido = null;
  var sondeo = null;
  var MAX_CONSULTAS = 45; // 45 x 4 s = 3 minutos
  var SVG_CHECK = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';

  // ---------- utilidades ----------

  function el(tag, clase, texto) {
    var nodo = document.createElement(tag);
    if (clase) nodo.className = clase;
    if (texto !== undefined && texto !== null) nodo.textContent = texto;
    return nodo;
  }

  function parametro(nombre) {
    try {
      return new URLSearchParams(window.location.search).get(nombre) || "";
    } catch (e) {
      return "";
    }
  }

  function macValida(mac) {
    return /^([0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}$/.test(mac) ? mac : "";
  }

  function macDeLaUrl() {
    return macValida(parametro("mac").trim());
  }

  function loginConfiable(valor) {
    var url;
    try { url = new URL(valor); } catch (e) { return ""; }
    if (url.protocol !== "http:" && url.protocol !== "https:") return "";
    if (url.username || url.password) return "";
    if (!/\/login\/?$/i.test(url.pathname)) return "";
    var host = url.hostname.toLowerCase();
    var privada = host === "wifi.interplus"
      || /^10\.\d{1,3}\.\d{1,3}\.\d{1,3}$/.test(host)
      || /^192\.168\.\d{1,3}\.\d{1,3}$/.test(host)
      || /^172\.(1[6-9]|2\d|3[0-1])\.\d{1,3}\.\d{1,3}$/.test(host);
    return privada ? url.origin + url.pathname : "";
  }

  function portalGuardado() {
    try {
      var dato = JSON.parse(sessionStorage.getItem("hotspot_venta_portal") || "{}");
      return dato && typeof dato === "object" ? dato : {};
    } catch (e) {
      return {};
    }
  }

  function recordarPortal() {
    var mac = macDeLaUrl();
    var router = parametro("router").trim();
    var login = loginConfiable(parametro("login").trim());
    if (!mac || !/^[A-Za-z0-9_.-]{2,64}$/.test(router) || !login) return;
    try {
      sessionStorage.setItem("hotspot_venta_portal", JSON.stringify({ mac: mac, router: router, login: login }));
    } catch (e) {}
  }

  function datosPortal() {
    var guardado = portalGuardado();
    var router = parametro("router").trim() || String(guardado.router || "");
    return {
      mac: macDeLaUrl() || macValida(String(guardado.mac || "")),
      router: /^[A-Za-z0-9_.-]{2,64}$/.test(router) ? router : "",
      login: loginConfiable(parametro("login").trim()) || loginConfiable(String(guardado.login || ""))
    };
  }

  function leerToken() {
    var deUrl = parametro("token");
    if (deUrl) return deUrl;
    try { return localStorage.getItem(clave) || ""; } catch (e) { return ""; }
  }

  function guardarToken(token) {
    try {
      localStorage.setItem(clave, token);
      localStorage.setItem(claveDesde, String(Date.now()));
    } catch (e) {}
  }

  function olvidarToken() {
    try {
      localStorage.removeItem(clave);
      localStorage.removeItem(claveDesde);
      sessionStorage.removeItem(claveEspera);
      sessionStorage.removeItem("hotspot_venta_aviso");
    } catch (e) {}
  }

  function marcarEsperaDePago() {
    try { sessionStorage.setItem(claveEspera, "1"); } catch (e) {}
  }

  function tokenReciente() {
    var desde = 0;
    try { desde = Number(localStorage.getItem(claveDesde)) || 0; } catch (e) { desde = 0; }
    return desde > 0 && Date.now() - desde < VIGENCIA_MS;
  }

  function volvioDelPago() {
    if (parametro("token")) return true;
    var marca = false;
    try { marca = sessionStorage.getItem(claveEspera) === "1"; } catch (e) { marca = false; }
    if (!marca || !tokenReciente()) return false;
    return true;
  }

  function guaranies(monto) {
    return "Gs. " + Math.round(monto).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
  }

  function fechaCorta(iso) {
    if (!iso) return "";
    var d = new Date(iso);
    if (isNaN(d.getTime())) return "";
    var dos = function (n) { return (n < 10 ? "0" : "") + n; };
    return dos(d.getDate()) + "/" + dos(d.getMonth() + 1) + " a las " + dos(d.getHours()) + ":" + dos(d.getMinutes());
  }

  function mostrarEstado(texto, esError) {
    cajaEstado.hidden = !texto;
    cajaEstado.textContent = texto || "";
    cajaEstado.className = esError ? "estado error" : "estado";
  }

  function mostrarCatalogo(visible) {
    cajaCatalogo.hidden = !visible;
  }

  function pararSondeo() {
    if (sondeo) clearInterval(sondeo);
    sondeo = null;
  }

  function volverAlCatalogo(mensaje, esError) {
    pararSondeo();
    olvidarToken();
    cajaEspera.hidden = true;
    cajaCred.hidden = true;
    mostrarEstado(mensaje || "", esError);
    mostrarCatalogo(true);
  }

  // ---------- catálogo ----------

  function mensajePlanes(texto) {
    cajaPlanes.textContent = "";
    cajaPlanes.appendChild(el("p", "ayuda", texto));
    cajaPlanes.setAttribute("aria-busy", "false");
  }

  function pintarPlanes(planes) {
    cajaPlanes.textContent = "";
    cajaPlanes.setAttribute("aria-busy", "false");
    if (!planes || !planes.length) {
      mensajePlanes("No hay planes a la venta en este momento.");
      return;
    }
    planes.forEach(function (plan) {
      var gigas = Number(plan.gigas) || 0;
      var ilimitado = !!plan.ilimitado || gigas <= 0;
      var precio = Number(plan.precio) || 0;
      var destacado = !!plan.mejor_precio && !ilimitado;
      var boton = el("button", "plan" + (destacado ? " destacado" : ""));
      boton.type = "button";

      if (destacado) boton.appendChild(el("span", "etiqueta", "Mejor precio por GB"));

      var icono = el("span", "plan-gigas");
      icono.setAttribute("aria-hidden", "true");
      icono.appendChild(el("strong", "", ilimitado ? "∞" : String(gigas)));
      icono.appendChild(el("small", "", ilimitado ? "libre" : "GB"));

      var texto = el("span", "plan-texto");
      texto.appendChild(el("span", "plan-nombre", plan.nombre || (ilimitado ? "Ilimitado" : gigas + " GB")));
      texto.appendChild(el("span", "plan-vigencia", ilimitado
        ? "Navegá sin tope por " + (plan.vigencia || "el tiempo del plan")
        : "Vigencia: " + (plan.vigencia || "hasta agotar los gigas")));

      var monto = el("span", "plan-precio");
      monto.appendChild(el("strong", "", plan.precio_texto || (precio ? guaranies(precio) : "")));
      monto.appendChild(el("small", "", "Elegir ›"));

      boton.setAttribute("aria-label",
        (plan.nombre || "Plan") + ", " + (ilimitado ? "datos ilimitados" : gigas + " GB") + ", " + (plan.precio_texto || guaranies(precio)) + ". Recibir el link por WhatsApp");
      boton.appendChild(icono);
      boton.appendChild(texto);
      boton.appendChild(monto);
      boton.addEventListener("click", function () { pedirWhatsapp(plan, boton); });
      cajaPlanes.appendChild(boton);
    });
  }

  function cargarPlanes() {
    if (!api) {
      mensajePlanes("Falta la dirección de Infinity en config.js.");
      return;
    }
    fetch(api + "/api/hotspot/planes", { cache: "no-store", headers: { "Accept": "application/json" } })
      .then(function (r) {
        if (!r.ok) throw new Error("planes");
        return r.json();
      })
      .then(function (data) { pintarPlanes((data && data.planes) || []); })
      .catch(function () {
        cajaPlanes.textContent = "";
        cajaPlanes.setAttribute("aria-busy", "false");
        cajaPlanes.appendChild(el("p", "ayuda", "No se pudieron cargar los planes."));
        var reintentar = el("button", "boton secundario", "Reintentar");
        reintentar.type = "button";
        reintentar.addEventListener("click", function () {
          mensajePlanes("Cargando planes…");
          cargarPlanes();
        });
        cajaPlanes.appendChild(reintentar);
      });
  }

  // ---------- espera del pago ----------

  function pintarEspera(checkoutUrl, agotado) {
    cajaCred.hidden = true;
    mostrarCatalogo(false);
    cajaEspera.hidden = false;
    cajaEspera.textContent = "";
    if (!agotado) cajaEspera.appendChild(el("div", "girando"));
    cajaEspera.appendChild(el("h2", "", agotado ? "Todavía no vemos el pago" : "Confirmando tu pago…"));
    cajaEspera.appendChild(el("p", "", agotado
      ? "Si ya pagaste, esperá un momento y tocá «Revisar de nuevo»."
      : "Si ya pagaste, tu usuario y PIN aparecen acá en unos segundos. No cierres esta página."));

    if (agotado) {
      var revisar = el("button", "boton", "Revisar de nuevo");
      revisar.type = "button";
      revisar.addEventListener("click", function () { seguir(leerToken()); });
      cajaEspera.appendChild(revisar);
    }
    if (checkoutUrl) {
      var pagar = el("a", "boton" + (agotado ? " secundario" : ""), "Volver a la página de pago");
      pagar.href = checkoutUrl;
      cajaEspera.appendChild(pagar);
    }
    var otro = el("button", "boton secundario", "Elegir otro plan");
    otro.type = "button";
    otro.addEventListener("click", function () { volverAlCatalogo(); });
    cajaEspera.appendChild(otro);
  }

  // ---------- credenciales ----------

  function copiarTexto(valor, boton) {
    var listo = function () {
      boton.textContent = "Copiado";
      boton.classList.add("listo");
      setTimeout(function () {
        boton.textContent = "Copiar";
        boton.classList.remove("listo");
      }, 2000);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(valor).then(listo).catch(function () { copiarViejo(valor) && listo(); });
    } else if (copiarViejo(valor)) {
      listo();
    }
  }

  // Los portales cautivos suelen abrir la página sin HTTPS, donde no hay navigator.clipboard.
  function copiarViejo(valor) {
    var area = document.createElement("textarea");
    area.value = valor;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try { ok = document.execCommand("copy"); } catch (e) { ok = false; }
    document.body.removeChild(area);
    return ok;
  }

  function dato(etiqueta, valor) {
    var fila = el("div", "dato");
    var bloque = el("div");
    bloque.appendChild(el("span", "", etiqueta));
    bloque.appendChild(el("strong", "", valor));
    var copiar = el("button", "copiar", "Copiar");
    copiar.type = "button";
    copiar.setAttribute("aria-label", "Copiar " + etiqueta.toLowerCase());
    copiar.addEventListener("click", function () { copiarTexto(valor, copiar); });
    fila.appendChild(bloque);
    fila.appendChild(copiar);
    return fila;
  }

  function mostrarCredenciales(data) {
    pararSondeo();
    mostrarEstado("");
    cajaEspera.hidden = true;
    mostrarCatalogo(false);
    cajaCred.hidden = false;
    cajaCred.textContent = "";

    var check = el("div", "check");
    check.innerHTML = SVG_CHECK;
    cajaCred.appendChild(check);
    cajaCred.appendChild(el("h2", "", "¡Pago confirmado!"));
    cajaCred.appendChild(el("p", "", "También te los enviamos por WhatsApp. En el Wi‑Fi Zone ingresalos en «CI o RUC» y «PIN»."));

    var datos = el("div", "datos");
    datos.appendChild(dato("Usuario", data.username || ""));
    datos.appendChild(dato("PIN", data.password || ""));
    cajaCred.appendChild(datos);

    var detalle = [];
    detalle.push(Number(data.gigas) > 0 ? data.gigas + " GB" : "Datos ilimitados");
    var vence = fechaCorta(data.vence_at);
    if (vence) detalle.push("vence el " + vence);
    if (detalle.length) cajaCred.appendChild(el("p", "vence", detalle.join(" · ")));

    cajaCred.appendChild(el("p", "nota", "Sacale una captura o anotalos: los vas a necesitar cada vez que te conectes."));

    var wifi = el("a", "boton", "Ir al Wi‑Fi Zone");
    wifi.href = "http://wifi.interplus/login";
    cajaCred.appendChild(wifi);

    var otra = el("button", "boton secundario", "Comprar más gigas");
    otra.type = "button";
    otra.addEventListener("click", function () {
      olvidarToken();
      cajaCred.hidden = true;
      mostrarCatalogo(true);
      cajaCatalogo.scrollIntoView({ behavior: "smooth", block: "start" });
    });
    cajaCred.appendChild(otra);
  }

  // ---------- consulta del estado ----------

  function consultar(token, alTerminar, mostrarEspera) {
    fetch(api + "/api/hotspot/ventas/" + encodeURIComponent(token), {
      cache: "no-store",
      headers: { "Accept": "application/json" }
    })
      .then(function (r) {
        if (r.status === 404) return { estado: "no-existe" };
        return r.json();
      })
      .then(function (data) {
        if (!data) return;
        if (data.estado === "pagado" && data.username) {
          mostrarCredenciales(data);
        } else if (data.estado === "pendiente") {
          if (mostrarEspera) pintarEspera(data.checkout_url || "");
          if (alTerminar) alTerminar(data);
        } else if (data.estado === "no-existe") {
          if (mostrarEspera) volverAlCatalogo();
          else olvidarToken();
        } else if (mostrarEspera) {
          volverAlCatalogo("El pago no se confirmó. Podés elegir un plan de nuevo.", true);
        } else {
          olvidarToken();
        }
      })
      .catch(function () {});
  }

  function seguir(token) {
    if (!api || !token) return;
    pararSondeo();
    pintarEspera("");
    var intentos = 0;
    var ultimoCheckout = "";
    var anotar = function (data) { ultimoCheckout = data.checkout_url || ultimoCheckout; };
    sondeo = setInterval(function () {
      intentos += 1;
      if (intentos > MAX_CONSULTAS) {
        pararSondeo();
        pintarEspera(ultimoCheckout, true);
        return;
      }
      consultar(token, anotar, true);
    }, 4000);
    consultar(token, anotar, true);
  }

  // ---------- compra ----------

  function leerWhatsappGuardado() {
    try { return localStorage.getItem(claveWa) || ""; } catch (e) { return ""; }
  }

  function pedirWhatsapp(plan, boton) {
    planElegido = plan;
    botonElegido = boton;
    mostrarEstado("");
    cajaEspera.hidden = true;
    mostrarCatalogo(false);
    cajaWa.hidden = false;
    textoWa.textContent = (plan.nombre || "Plan") + " · " + (plan.precio_texto || guaranies(Number(plan.precio) || 0))
      + ". Te mandamos el link para pagar y, cuando se acredite, el usuario y el PIN.";
    if (!inputWa.value) inputWa.value = leerWhatsappGuardado();
    inputWa.focus();
  }

  function cerrarWhatsapp() {
    cajaWa.hidden = true;
    planElegido = null;
    mostrarCatalogo(true);
  }

  function comprar(plan, boton, whatsapp) {
    pararSondeo();
    if (!api) {
      mostrarEstado("Falta la dirección de Infinity en config.js.", true);
      return;
    }
    var enviar = formWa.querySelector("button[type=submit]");
    if (enviar) enviar.disabled = true;
    if (boton) boton.disabled = true;
    mostrarEstado("");

    var reactivar = function (mensaje) {
      if (enviar) enviar.disabled = false;
      if (boton) boton.disabled = false;
      mostrarEstado(mensaje, true);
      cajaWa.hidden = false;
    };

    fetch(api + "/api/hotspot/comprar", {
      method: "POST",
      headers: { "Content-Type": "application/json", "Accept": "application/json" },
      body: JSON.stringify({ plan_id: plan.id, mac: datosPortal().mac, whatsapp: whatsapp })
    })
      .then(function (r) {
        return r.json().then(function (data) { return { ok: r.ok, data: data }; });
      })
      .then(function (res) {
        if (enviar) enviar.disabled = false;
        if (boton) boton.disabled = false;
        if (!res.ok || !res.data || !res.data.token) {
          reactivar((res.data && res.data.mensaje) || "No se pudo preparar el pago.");
          return;
        }
        try { localStorage.setItem(claveWa, whatsapp); } catch (e) {}
        guardarToken(res.data.token);
        cajaWa.hidden = true;
        var numero = res.data.whatsapp || whatsapp;
        seguir(res.data.token);
        if (res.data.whatsapp_enviado) {
          var aviso = "Listo. Te enviamos el link de pago al " + numero + ". Cuando pagues, el usuario y el PIN llegan a ese WhatsApp.";
          try { sessionStorage.setItem("hotspot_venta_aviso", aviso); } catch (e) {}
          mostrarEstado(aviso);
          activarTrial(res.data.token);
          return;
        }
        mostrarEstado("No pudimos enviar el WhatsApp. Podés abrir el pago desde acá.", true);
      })
      .catch(function () {
        reactivar("No se pudo preparar el pago. Revisá la conexión e intentá de nuevo.");
      });
  }

  function activarTrial(token) {
    var portal = datosPortal();
    if (!api || !portal.mac || !portal.router || !portal.login) return;
    var aviso = "";
    try { aviso = sessionStorage.getItem("hotspot_venta_aviso") || ""; } catch (e) { aviso = ""; }
    mostrarEstado("Link enviado. Activando 3 minutos de internet para que puedas pagar…");
    fetch(api + "/api/hotspot/acceso-compra", {
      method: "POST",
      headers: { "Content-Type": "application/json", "Accept": "application/json" },
      body: JSON.stringify({ mac: portal.mac, router: portal.router })
    })
      .then(function (r) {
        return r.json().then(function (data) { return { ok: r.ok, data: data }; });
      })
      .then(function (res) {
        if (!res.ok || !res.data || !res.data.username || !res.data.password) {
          var extra = res.data && res.data.mensaje ? " " + res.data.mensaje : "";
          mostrarEstado((aviso || "Link enviado.") + extra);
          return;
        }
        marcarEsperaDePago();
        var dst = new URL("https://interplus.com.py/hotspot/");
        dst.searchParams.set("mac", portal.mac);
        dst.searchParams.set("router", portal.router);
        dst.searchParams.set("login", portal.login);
        if (token) dst.searchParams.set("token", token);
        window.location.href = portal.login
          + "?username=" + encodeURIComponent(res.data.username)
          + "&password=" + encodeURIComponent(res.data.password)
          + "&dst=" + encodeURIComponent(dst.toString());
      })
      .catch(function () {
        if (aviso) mostrarEstado(aviso);
      });
  }

  if (formWa) {
    formWa.addEventListener("submit", function (evento) {
      evento.preventDefault();
      if (!planElegido) return;
      var numero = (inputWa.value || "").trim();
      if (numero.replace(/\D/g, "").length < 9) {
        mostrarEstado("Escribí un celular de Paraguay, Argentina, Brasil o España.", true);
        inputWa.focus();
        return;
      }
      comprar(planElegido, botonElegido, numero);
    });
  }
  var cancelarWa = document.getElementById("wa-cancelar");
  if (cancelarWa) cancelarWa.addEventListener("click", cerrarWhatsapp);

  // ---------- inicio ----------

  recordarPortal();
  var tokenUrl = parametro("token");
  var token = tokenUrl || leerToken();
  if (token && (tokenUrl || volvioDelPago())) {
    if (tokenUrl) guardarToken(tokenUrl);
    seguir(token);
    var aviso = "";
    try { aviso = sessionStorage.getItem("hotspot_venta_aviso") || ""; } catch (e) { aviso = ""; }
    if (aviso) mostrarEstado(aviso);
  } else if (token) {
    var vistos = 0;
    var mirar = function () {
      consultar(token, function (data) {
        if (!data || data.estado !== "pendiente" || leerToken() !== token) return;
        vistos += 1;
        if (vistos < 8) return;
        pararSondeo();
        if (leerToken() === token) olvidarToken();
      }, false);
    };
    mirar();
    sondeo = setInterval(mirar, 4000);
  }
  cargarPlanes();
})();
