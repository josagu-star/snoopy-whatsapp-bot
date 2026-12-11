/*
 * Panel de ejemplo (JavaScript puro, sin librerías).
 * Hace polling: la lista cada 5 s y los mensajes de la conversación abierta cada 3 s,
 * pidiendo solo lo nuevo con desde_id.
 * Llama a panel-ejemplo.php?api=..., que agrega el token en el servidor.
 *
 * Evita duplicados visuales: cada burbuja tiene data-msg-id; si el polling
 * trae un mensaje ya pintado (o un estado de entrega nuevo) se actualiza
 * en el sitio en vez de agregarlo otra vez.
 */
(function () {
  'use strict';

  if (window.__crmPanelIniciado) { return; }
  window.__crmPanelIniciado = true;

  var API = 'panel-ejemplo.php?api=';
  var convActual = null;      // objeto de la conversación abierta en pantalla
  var ultimoId = 0;           // último mensaje ya pintado (para desde_id)
  var enviando = false;       // un solo envío a la vez
  var cerrando = false;       // un solo cierre / una sola despedida
  var cargaSeq = 0;           // ignora respuestas viejas de un polling superpuesto
  var cargaEnCurso = false;   // no apila otro GET si el anterior sigue en el aire (SQL lento)
  var el = function (id) { return document.getElementById(id); };

  function nonce() {
    if (window.crypto && typeof crypto.randomUUID === 'function') {
      return crypto.randomUUID();
    }
    return 'idemp-' + Date.now() + '-' + Math.random().toString(16).slice(2) + Math.random().toString(16).slice(2);
  }

  function llamar(accion, query, cuerpo) {
    var opciones = { headers: { 'X-Panel': '1' }, credentials: 'same-origin' };
    var url = API + accion;
    if (cuerpo) {
      opciones.method = 'POST';
      opciones.headers['Content-Type'] = 'application/json';
      opciones.body = JSON.stringify(cuerpo);
    } else if (query) {
      url += '&' + new URLSearchParams(query).toString();
    }
    return fetch(url, opciones).then(function (r) {
      return r.json().then(function (j) { j._http = r.status; return j; });
    });
  }

  function hora(iso) {
    if (!iso) { return ''; }
    return new Date(iso).toLocaleString('es-CO', { timeZone: 'America/Bogota', hour: '2-digit', minute: '2-digit', day: '2-digit', month: 'short' });
  }

  function aviso(texto) { el('aviso').textContent = texto || ''; }

  // ---- Lista de conversaciones -------------------------------------------
  function pintarLista(convs) {
    var cont = el('lista');
    cont.textContent = '';
    if (!convs.length) {
      var v = document.createElement('div');
      v.className = 'vacio';
      v.textContent = 'No hay conversaciones abiertas.';
      cont.appendChild(v);
      return;
    }
    convs.forEach(function (c) {
      var d = document.createElement('div');
      d.className = 'conv' + (convActual && convActual.id === c.id ? ' activa' : '');
      var b = document.createElement('b');
      b.textContent = (c.nombre || c.wa_id) + ' ';
      var e = document.createElement('span');
      e.className = 'etq ' + c.estado;
      e.textContent = c.estado.replace('_', ' ');
      b.appendChild(e);
      var s = document.createElement('small');
      s.textContent = c.ultimo_mensaje || '';
      d.appendChild(b);
      d.appendChild(s);
      d.onclick = function () { abrir(c); };
      cont.appendChild(d);
    });
  }

  function cargarLista() {
    llamar('conversaciones', { estado: 'abiertas' }).then(function (r) {
      if (r.ok) { pintarLista(r.conversaciones); }
      else if (r._http === 401) { el('lista').textContent = 'Sesión vencida: recarga la página.'; }
      else { aviso(r.mensaje); }
    }).catch(function () { aviso('Sin conexión con el servidor.'); });
  }

  // ---- Conversación abierta ----------------------------------------------
  function abrir(c) {
    convActual = c;
    ultimoId = 0;
    cargaSeq++;
    cargaEnCurso = false;
    el('mensajes').textContent = '';
    aviso('');
    actualizarBarra(c);
    cargarMensajes();
  }

  function actualizarBarra(c) {
    convActual = c;
    el('titulo').textContent = (c.nombre || c.wa_id) + ' · ' + c.estado.replace('_', ' ');
    el('ventana').textContent = c.ventana_24h_abierta ? '' : '⚠ Ventana de 24 h cerrada: solo plantilla';
    var abierta = c.estado !== 'cerrada';
    el('btnTomar').disabled = c.estado !== 'pendiente';
    el('btnCerrar').disabled = !abierta;
    var puedeEscribir = c.estado === 'en_atencion' && c.ventana_24h_abierta && !enviando;
    el('texto').disabled = !puedeEscribir;
    el('btnEnviar').disabled = !puedeEscribir;
  }

  function marca(m) {
    if (m.direccion !== 'saliente') { return ''; }
    return { enviado: ' ✓', entregado: ' ✓✓', leido: ' ✓✓ (leído)', fallido: ' ✗ falló' }[m.estado_entrega] || '';
  }

  function metaTexto(m) {
    return m.autor + ' · ' + hora(m.fecha) + marca(m);
  }

  function nodoMensaje(id) {
    return el('mensajes').querySelector('[data-msg-id="' + String(id) + '"]');
  }

  function aplicarEstado(id, estado, error) {
    var d = nodoMensaje(id);
    if (!d) { return; }
    var meta = d.querySelector('.meta');
    if (!meta) { return; }
    var autor = meta.getAttribute('data-autor') || '';
    var fecha = meta.getAttribute('data-fecha') || '';
    var direccion = d.className.indexOf('saliente') !== -1 ? 'saliente' : 'entrante';
    meta.textContent = metaTexto({
      autor: autor,
      fecha: fecha,
      direccion: direccion,
      estado_entrega: estado,
      error_entrega: error || null
    });
  }

  function pintarMensaje(m, cont, abajo) {
    var existente = nodoMensaje(m.id);
    if (!existente && m.wamid) {
      existente = el('mensajes').querySelector('[data-wamid="' + String(m.wamid).replace(/"/g, '') + '"]');
    }
    if (existente) {
      existente.setAttribute('data-msg-id', String(m.id));
      aplicarEstado(m.id, m.estado_entrega, m.error_entrega);
      return false;
    }
    var d = document.createElement('div');
    d.className = 'm ' + m.direccion + (m.autor === 'bot' ? ' bot' : '');
    d.setAttribute('data-msg-id', String(m.id));
    if (m.wamid) { d.setAttribute('data-wamid', String(m.wamid)); }
    d.appendChild(document.createTextNode(m.texto || ''));   // textContent: nunca HTML del cliente
    var meta = document.createElement('span');
    meta.className = 'meta';
    meta.setAttribute('data-autor', m.autor || '');
    meta.setAttribute('data-fecha', m.fecha || '');
    meta.textContent = metaTexto(m);
    d.appendChild(meta);
    cont.appendChild(d);
    return true;
  }

  function pintarMensajes(lista) {
    var cont = el('mensajes');
    var abajo = cont.scrollHeight - cont.scrollTop - cont.clientHeight < 60;
    var agrego = false;
    (lista || []).forEach(function (m) {
      if (pintarMensaje(m, cont, abajo)) { agrego = true; }
    });
    if (abajo && agrego) { cont.scrollTop = cont.scrollHeight; }
  }

  function cargarMensajes(forzar) {
    if (!convActual) { return; }
    if (cargaEnCurso && !forzar) { return; }
    var id = convActual.id;
    var seq = ++cargaSeq;
    var desde = ultimoId;
    cargaEnCurso = true;
    llamar('mensajes', { conversacion_id: id, desde_id: desde }).then(function (r) {
      if (seq !== cargaSeq || !convActual || convActual.id !== id || !r.ok) { return; }
      pintarMensajes(r.mensajes);
      (r.estados_entrega || []).forEach(function (e) {
        aplicarEstado(e.id, e.estado_entrega, e.error_entrega);
      });
      var uid = r.ultimo_id;
      if (typeof uid === 'string' && /^\d+$/.test(uid)) { uid = parseInt(uid, 10); }
      if (typeof uid === 'number' && uid > ultimoId) {
        ultimoId = uid;
      }
      actualizarBarra(r.conversacion);
    }).then(function () {
      if (seq === cargaSeq) { cargaEnCurso = false; }
    }, function () {
      if (seq === cargaSeq) { cargaEnCurso = false; }
    });
  }

  // ---- Acciones ----------------------------------------------------------
  el('btnTomar').onclick = function () {
    llamar('tomar', null, { conversacion_id: convActual.id }).then(function (r) {
      if (r.ok) { abrir(r.conversacion); cargarLista(); } else { aviso(r.mensaje); }
    });
  };

  el('btnCerrar').onclick = function () {
    if (!convActual || cerrando) { return; }
    if (!confirm('¿Cerrar la conversación? Snoopy vuelve a atender al cliente.')) { return; }
    cerrando = true;
    el('btnCerrar').disabled = true;
    var convId = convActual.id;
    llamar('cerrar', null, { conversacion_id: convId, despedida: true }).then(function (r) {
      if (!r.ok) {
        aviso(r.mensaje);
        cerrando = false;
        if (convActual && convActual.id === convId) { actualizarBarra(convActual); }
        return;
      }
      if (r.despedida_motivo) { aviso('Cerrada, pero no se envió la despedida (' + r.despedida_motivo + ').'); }
      convActual = null;
      ultimoId = 0;
      el('titulo').textContent = 'Elige una conversación';
      el('mensajes').textContent = '';
      el('btnTomar').disabled = el('btnCerrar').disabled = el('texto').disabled = el('btnEnviar').disabled = true;
      cargarLista();
    }).catch(function () {
      aviso('Sin conexión con el servidor.');
      if (convActual && convActual.id === convId) { actualizarBarra(convActual); }
    }).then(function () {
      cerrando = false;
    });
  };

  el('envio').onsubmit = function (ev) {
    ev.preventDefault();
    var texto = el('texto').value.trim();
    if (!texto || !convActual || enviando) { return; }
    enviando = true;
    el('btnEnviar').disabled = true;
    var convId = convActual.id;
    llamar('enviar', null, {
      conversacion_id: convId,
      texto: texto,
      idempotencia: nonce()
    }).then(function (r) {
      if (r.ok) { el('texto').value = ''; aviso(''); cargarMensajes(true); }
      else { aviso(r.mensaje || 'No se pudo enviar.'); }   // ej. ventana de 24 h cerrada
    }).catch(function () {
      aviso('Sin conexión con el servidor.');
    }).then(function () {
      enviando = false;
      if (convActual && convActual.id === convId) { actualizarBarra(convActual); }
    });
  };

  // Enter envía; Shift+Enter hace salto de línea. Solo dispara el submit del form (un listener).
  el('texto').onkeydown = function (ev) {
    if (ev.key === 'Enter' && !ev.shiftKey) { ev.preventDefault(); el('envio').requestSubmit(); }
  };

  cargarLista();
  setInterval(cargarLista, 5000);
  setInterval(cargarMensajes, 3000);
})();
