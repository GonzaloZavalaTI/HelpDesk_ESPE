let usuarioActual = null;
let html5QrScanner = null;
let camaraActiva = false;

// Extrae el codigo de activo tanto de un texto plano (ACT-...) como de una URL con ?codigo=
function extraerCodigoActivo(texto = "") {
  const limpio = String(texto).trim();
  if (!limpio) return "";

  try {
    if (limpio.startsWith("http://") || limpio.startsWith("https://")) {
      const url = new URL(limpio);
      const param = url.searchParams.get("codigo");
      if (param) return param.trim().toUpperCase();
    }
  } catch {}

  const match = limpio.match(/codigo=([^&\s]+)/i);
  if (match && match[1]) {
    return decodeURIComponent(match[1]).trim().toUpperCase();
  }
  return limpio.toUpperCase();
}

function mostrarAlerta(mensaje, tipo = "info") {
  const box = document.getElementById("alertaQr");
  box.textContent = mensaje;
  box.className = `alert alert-${tipo} py-2 small`;
}

document.addEventListener("DOMContentLoaded", async () => {
  const params = new URLSearchParams(window.location.search);
  const codigoUrl = extraerCodigoActivo(params.get("codigo") || "");

  // Si llega desde camara nativa sin sesion, redirige al login conservando el destino
  try {
    const res = await apiFetch("/auth/me.php");
    usuarioActual = res.usuario;
  } catch {
    const destino =
      window.location.pathname.split("/").pop() + window.location.search;
    window.location.href = `index.html?next=${encodeURIComponent(destino)}`;
    return;
  }

  document.getElementById("badgeRol").textContent =
    usuarioActual.rol === "admin_tecnico" ? "Técnico / Admin" : "Usuario Final";
  document.getElementById("linkVolver").href =
    usuarioActual.rol === "admin_tecnico" ? "dashboard.html" : "portal.html";

  // Permite disparo inmediato al leer con escaner HID (envia Enter al finalizar)
  document.getElementById("inputCodigoQr").addEventListener("keydown", (e) => {
    if (e.key === "Enter") {
      e.preventDefault();
      consultarActivoDesdeInput();
    }
  });

  if (codigoUrl) {
    document.getElementById("inputCodigoQr").value = codigoUrl;
    await consultarActivo(codigoUrl);
  }
});

async function consultarActivoDesdeInput() {
  const raw = document.getElementById("inputCodigoQr").value;
  const codigo = extraerCodigoActivo(raw);
  if (!codigo) return;
  document.getElementById("inputCodigoQr").value = codigo;
  await consultarActivo(codigo);
}

async function consultarActivo(codigo) {
  try {
    const data = await apiFetch(
      `/activos.php?codigo=${encodeURIComponent(codigo)}`,
    );
    const a = data.activo;

    document.getElementById("eqCodigo").textContent = a.codigo;
    document.getElementById("eqNombre").textContent = a.nombre;
    document.getElementById("eqDetalle").textContent =
      `${a.tipo} | ${a.marca} ${a.modelo} | ${a.ubicacion}`;
    document.getElementById("eqEstado").textContent = a.estado;
    document.getElementById("mActivoCodigo").value = a.codigo;

    renderHistorial(data.historial_tickets || []);

    // Si es tecnico, consulta tickets activos para habilitar toma rapida a En Proceso
    if (usuarioActual.rol === "admin_tecnico") {
      await cargarTicketsActivosDelEquipo(a.codigo);
    }

    document.getElementById("panelActivo").classList.remove("d-none");
    mostrarAlerta(`Activo ${a.codigo} identificado y precargado.`, "success");
    document.getElementById("mTitulo").focus();
  } catch (err) {
    document.getElementById("panelActivo").classList.add("d-none");
    mostrarAlerta(err.message, "danger");
  }
}

function renderHistorial(historial) {
  const cont = document.getElementById("listaHistorialMovil");
  if (!historial.length) {
    cont.innerHTML =
      '<p class="text-muted mb-0">Este equipo no registra fallas previas.</p>';
    return;
  }

  cont.innerHTML = historial
    .map(
      (t) => `
    <div class="border-bottom py-2">
      <div class="d-flex justify-content-between">
        <strong>${escapeHtml(t.codigo_ticket)}</strong>
        <span class="badge bg-secondary">${escapeHtml(t.estado)}</span>
      </div>
      <div>${escapeHtml(t.titulo)}</div>
      <small class="text-muted">Prioridad: ${escapeHtml(t.prioridad)} | ${formatFecha(t.fecha_creacion)}</small>
    </div>
  `,
    )
    .join("");
}

async function cargarTicketsActivosDelEquipo(activoCodigo) {
  const bloque = document.getElementById("bloqueTecnico");
  const cont = document.getElementById("listaTicketsActivos");
  bloque.classList.remove("d-none");

  const data = await apiFetch(
    `/tickets.php?activo_codigo=${encodeURIComponent(activoCodigo)}`,
  );
  const activos = (data.tickets || []).filter(
    (t) => t.estado === "Abierto" || t.estado === "En Proceso",
  );

  if (!activos.length) {
    cont.innerHTML =
      '<p class="text-muted mb-0">No hay tickets abiertos o en proceso para este equipo.</p>';
    return;
  }

  cont.innerHTML = activos
    .map(
      (t) => `
    <div class="border rounded p-2 mb-2 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-1">
        <strong>${escapeHtml(t.codigo_ticket)}</strong>
        ${renderSlaBadge(t.sla_detalle)}
      </div>
      <div class="mb-2">${escapeHtml(t.titulo)} <span class="text-muted">(${escapeHtml(t.estado)})</span></div>
      ${
        t.estado === "Abierto"
          ? `<button class="btn btn-primary btn-sm w-100" onclick="pasarAEnProceso('${escapeHtml(t.codigo_ticket)}', '${escapeHtml(activoCodigo)}')">Atender en Sitio (Pasar a En Proceso)</button>`
          : '<span class="badge bg-info text-dark">En atención actualmente</span>'
      }
    </div>
  `,
    )
    .join("");
}

async function pasarAEnProceso(codigoTicket, activoCodigo) {
  try {
    await apiFetch("/tickets.php", {
      method: "PATCH",
      body: JSON.stringify({
        codigo_ticket: codigoTicket,
        estado: "En Proceso",
        tecnico_email: usuarioActual.email,
        comentario: "Atencion iniciada en sitio mediante escaneo de codigo QR.",
      }),
    });
    mostrarAlerta(
      `Ticket ${codigoTicket} actualizado a En Proceso.`,
      "success",
    );
    await consultarActivo(activoCodigo);
  } catch (err) {
    mostrarAlerta(err.message, "danger");
  }
}

document
  .getElementById("formTicketMovil")
  .addEventListener("submit", async (e) => {
    e.preventDefault();
    const btn = document.getElementById("btnCrearTicketMovil");
    const activoCodigo = document.getElementById("mActivoCodigo").value;
    btn.disabled = true;

    try {
      const res = await apiFetch("/tickets.php", {
        method: "POST",
        body: JSON.stringify({
          activo_codigo: activoCodigo,
          titulo: document.getElementById("mTitulo").value.trim(),
          prioridad: document.getElementById("mPrioridad").value,
          descripcion: document.getElementById("mDescripcion").value.trim(),
        }),
      });
      e.target.reset();
      document.getElementById("mActivoCodigo").value = activoCodigo;
      mostrarAlerta(
        `Ticket ${res.ticket.codigo_ticket} creado correctamente con SLA de ${res.ticket.sla_horas}h.`,
        "success",
      );
      await consultarActivo(activoCodigo);
    } catch (err) {
      mostrarAlerta(err.message, "danger");
    } finally {
      btn.disabled = false;
    }
  });

// Inicia la camara del dispositivo con html5-qrcode (requiere localhost o HTTPS)
async function iniciarCamaraQr() {
  if (camaraActiva) return;
  const readerEl = document.getElementById("qrReader");
  readerEl.classList.remove("d-none");

  try {
    html5QrScanner = new Html5Qrcode("qrReader");
    await html5QrScanner.start(
      { facingMode: "environment" },
      { fps: 10, qrbox: { width: 220, height: 220 } },
      async (decodedText) => {
        const codigo = extraerCodigoActivo(decodedText);
        if (!codigo) return;
        await detenerCamaraQr();
        document.getElementById("inputCodigoQr").value = codigo;
        await consultarActivo(codigo);
      },
      () => {},
    );

    camaraActiva = true;
    document.getElementById("btnIniciarCamara").classList.add("d-none");
    document.getElementById("btnDetenerCamara").classList.remove("d-none");
  } catch (err) {
    readerEl.classList.add("d-none");
    mostrarAlerta(
      "No se pudo abrir la camara en este navegador (en red local HTTP use la camara nativa del celular sobre el QR tipo URL o escriba el codigo).",
      "warning",
    );
  }
}

async function detenerCamaraQr() {
  if (html5QrScanner && camaraActiva) {
    await html5QrScanner.stop().catch(() => {});
    html5QrScanner.clear();
  }
  camaraActiva = false;
  document.getElementById("qrReader").classList.add("d-none");
  document.getElementById("btnIniciarCamara").classList.remove("d-none");
  document.getElementById("btnDetenerCamara").classList.add("d-none");
}
