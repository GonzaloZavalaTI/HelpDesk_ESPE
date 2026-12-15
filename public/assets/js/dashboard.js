let charts = {};
let tecnicosCache = [];
let ticketActualCodigo = null;
let qrCodigoActual = "";
let modalTicket, modalActivo, modalQr, modalTicketQr;

document.addEventListener("DOMContentLoaded", async () => {
  const user = await verificarSesion("admin_tecnico");
  if (!user) return;

  document.getElementById("userInfo").textContent =
    `${user.nombre} (${user.departamento})`;
  modalTicket = new bootstrap.Modal(document.getElementById("modalTicket"));
  modalActivo = new bootstrap.Modal(document.getElementById("modalActivo"));
  modalQr = new bootstrap.Modal(document.getElementById("modalQr"));
  modalTicketQr = new bootstrap.Modal(document.getElementById("modalTicketQr"));

  // Dispara la consulta rapida al recibir Enter desde un escaner QR HID
  const inputHid = document.getElementById("hidQrDashboard");
  if (inputHid) {
    inputHid.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        e.preventDefault();
        buscarQrDashboard();
      }
    });
  }

  await Promise.all([cargarDashboard(), cargarTickets(), cargarActivos()]);
});

// Carga KPIs y los 3 graficos alimentados por Aggregation Pipelines de MongoDB
async function cargarDashboard() {
  const data = await apiFetch("/dashboard.php");
  const k = data.resumen.kpis;
  tecnicosCache = data.tecnicos || [];

  document.getElementById("kpiActivos").textContent =
    data.resumen.total_activos;
  document.getElementById("kpiTotal").textContent = k.total_tickets;
  document.getElementById("kpiAbiertos").textContent = k.tickets_activos;
  document.getElementById("kpiVencidos").textContent = k.activos_vencidos;
  document.getElementById("kpiSlaPct").textContent =
    `${k.porcentaje_cumplimiento_sla}%`;

  renderGraficoEstados(data.graficos.tickets_por_estado);
  renderGraficoTecnicos(data.graficos.carga_por_tecnico);
  renderGraficoSla(data.graficos.sla_semanal);
}

function renderGraficoEstados(items) {
  charts.estados?.destroy();
  charts.estados = new Chart(document.getElementById("chartEstados"), {
    type: "doughnut",
    data: {
      labels: items.map((i) => i.estado),
      datasets: [
        {
          data: items.map((i) => i.total),
          backgroundColor: ["#0d6efd", "#ffc107", "#198754", "#6c757d"],
        },
      ],
    },
  });
}

function renderGraficoTecnicos(items) {
  charts.tecnicos?.destroy();
  charts.tecnicos = new Chart(document.getElementById("chartTecnicos"), {
    type: "bar",
    data: {
      labels: items.map((i) => i.tecnico),
      datasets: [
        {
          label: "Activos",
          data: items.map((i) => i.activos),
          backgroundColor: "#0d6efd",
        },
        {
          label: "Resueltos/Cerrados",
          data: items.map((i) => i.resueltos_cerrados),
          backgroundColor: "#198754",
        },
      ],
    },
    options: { scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } } },
  });
}

function renderGraficoSla(items) {
  charts.sla?.destroy();
  charts.sla = new Chart(document.getElementById("chartSla"), {
    type: "bar",
    data: {
      labels: items.map((i) => i.semana),
      datasets: [
        {
          label: "SLA Cumplido",
          data: items.map((i) => i.cumplidos),
          backgroundColor: "#198754",
        },
        {
          label: "SLA Incumplido",
          data: items.map((i) => i.incumplidos),
          backgroundColor: "#dc3545",
        },
      ],
    },
    options: { scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } } },
  });
}

// Lista los tickets aplicando filtros de estado y prioridad
async function cargarTickets() {
  const params = new URLSearchParams();
  const est = document.getElementById("filtroEstado").value;
  const pri = document.getElementById("filtroPrioridad").value;
  if (est) params.append("estado", est);
  if (pri) params.append("prioridad", pri);

  const data = await apiFetch(`/tickets.php?${params.toString()}`);
  const tbody = document.getElementById("tbodyTickets");
  tbody.innerHTML = data.tickets
    .map(
      (t) => `
    <tr>
      <td class="fw-bold">${escapeHtml(t.codigo_ticket)}</td>
      <td>${escapeHtml(t.activo_codigo)}<br><small class="text-muted">${escapeHtml(t.activo_nombre)}</small></td>
      <td>${escapeHtml(t.titulo)}</td>
      <td><span class="badge bg-dark">${escapeHtml(t.prioridad)}</span></td>
      <td>${escapeHtml(t.estado)}</td>
      <td>${escapeHtml(t.tecnico_asignado?.nombre || "Sin asignar")}</td>
      <td>${renderSlaBadge(t.sla_detalle)}</td>
      <td><button class="btn btn-sm btn-outline-primary" onclick="abrirModalTicket('${t.codigo_ticket}')">Gestionar</button></td>
    </tr>
  `,
    )
    .join("");
}

async function abrirModalTicket(codigo) {
  const data = await apiFetch(
    `/tickets.php?codigo_ticket=${encodeURIComponent(codigo)}`,
  );
  const t = data.ticket;
  ticketActualCodigo = t.codigo_ticket;

  document.getElementById("mtTitulo").textContent =
    `${t.codigo_ticket} - ${t.titulo}`;
  document.getElementById("mtEstado").value = t.estado;
  document.getElementById("mtComentario").value = "";
  document.getElementById("btnPdfActa").href =
    `../reportes/acta_cierre_pdf.php?codigo_ticket=${encodeURIComponent(t.codigo_ticket)}`;

  const selTec = document.getElementById("mtTecnico");
  selTec.innerHTML =
    '<option value="">Sin asignar</option>' +
    tecnicosCache
      .map(
        (tec) =>
          `<option value="${tec.email}">${escapeHtml(tec.nombre)}</option>`,
      )
      .join("");
  selTec.value = t.tecnico_asignado?.email || "";

  const lista = document.getElementById("mtComentariosLista");
  lista.innerHTML =
    (t.comentarios || [])
      .map(
        (c) => `
    <div class="mb-2 pb-2 border-bottom">
      <strong>${escapeHtml(c.autor_nombre)}</strong>
      <span class="text-muted">(${formatFecha(c.fecha)})</span>
      <div>${escapeHtml(c.mensaje)}</div>
    </div>
  `,
      )
      .join("") || '<p class="text-muted mb-0">Sin comentarios.</p>';

  modalTicket.show();
}

async function guardarCambiosTicket() {
  const payload = {
    codigo_ticket: ticketActualCodigo,
    estado: document.getElementById("mtEstado").value,
    tecnico_email: document.getElementById("mtTecnico").value,
  };
  const comentario = document.getElementById("mtComentario").value.trim();
  if (comentario) payload.comentario = comentario;

  try {
    await apiFetch("/tickets.php", {
      method: "PATCH",
      body: JSON.stringify(payload),
    });
    modalTicket.hide();
    await Promise.all([cargarTickets(), cargarDashboard()]);
  } catch (err) {
    alert(err.message);
  }
}

// Carga el inventario completo de activos TI
async function cargarActivos() {
  const data = await apiFetch("/activos.php");
  const tbody = document.getElementById("tbodyActivos");
  tbody.innerHTML = data.activos
    .map((a) => {
      const activoJson = JSON.stringify(a).replace(/'/g, "&#39;");
      return `
      <tr>
        <td class="fw-bold">${escapeHtml(a.codigo)}</td>
        <td>${escapeHtml(a.nombre)}<br><small class="text-muted">${escapeHtml(a.marca)} ${escapeHtml(a.modelo)}</small></td>
        <td>${escapeHtml(a.tipo)}</td>
        <td>${escapeHtml(a.ubicacion)}</td>
        <td><span class="badge bg-secondary">${escapeHtml(a.estado)}</span></td>
        <td>
          <button class="btn btn-sm btn-outline-dark me-1" onclick="verQr('${a.codigo}')">QR</button>
          <button class="btn btn-sm btn-outline-primary me-1" onclick='abrirModalEditarActivo(${activoJson})'>Editar</button>
          <button class="btn btn-sm btn-outline-danger" onclick="eliminarActivo('${a.codigo}')">Eliminar</button>
        </td>
      </tr>
    `;
    })
    .join("");
}

// Abre el modal QR permitiendo alternar entre codigo plano (HID) y URL movil
function verQr(codigo) {
  qrCodigoActual = codigo;
  document.getElementById("qrTitulo").textContent = codigo;
  const hostInput = document.getElementById("qrHostIp");
  if (hostInput && !hostInput.value) {
    hostInput.value = window.location.host;
  }
  cambiarModoQr("codigo");
  modalQr.show();
}

function cambiarModoQr(modo) {
  const host = (
    document.getElementById("qrHostIp")?.value || window.location.host
  ).trim();
  const subtitulo = document.getElementById("qrSubtitulo");
  const url =
    modo === "url"
      ? `../api/qr.php?codigo=${encodeURIComponent(qrCodigoActual)}&modo=url&host=${encodeURIComponent(host)}&t=${Date.now()}`
      : `../api/qr.php?codigo=${encodeURIComponent(qrCodigoActual)}&modo=codigo&t=${Date.now()}`;

  subtitulo.textContent =
    modo === "url" ? `Enlace móvil (${host})` : "Código plano (Escáner HID)";
  document.getElementById("qrImagen").src = url;
}

// Abre una ventana de impresion limpia con la etiqueta QR del equipo
function imprimirEtiquetaQr() {
  const imgSrc = document.getElementById("qrImagen").src;
  const ventana = window.open("", "_blank", "width=360,height=420");
  if (!ventana) return;
  ventana.document.write(`
    <html><body style="font-family:Arial,sans-serif;text-align:center;padding:20px;">
      <h3 style="margin:0 0 8px 0;">HelpDesk ESPE</h3>
      <img src="${imgSrc}" style="width:220px;height:220px;">
      <p style="font-weight:bold;font-size:18px;margin:8px 0 0 0;">${escapeHtml(qrCodigoActual)}</p>
      <script>window.onload = () => window.print();<\/script>
    </body></html>
  `);
  ventana.document.close();
}

// Extrae el codigo de activo tanto de texto plano como de una URL con ?codigo=
function extraerCodigoQrDash(texto = "") {
  const limpio = String(texto).trim();
  const match = limpio.match(/codigo=([^&\s]+)/i);
  if (match && match[1])
    return decodeURIComponent(match[1]).trim().toUpperCase();
  return limpio.toUpperCase();
}

// Consulta la API por codigo QR y precarga el modal de nuevo ticket e historial
async function buscarQrDashboard() {
  const input = document.getElementById("hidQrDashboard");
  const codigo = extraerCodigoQrDash(input.value);
  if (!codigo) return;

  try {
    const data = await apiFetch(
      `/activos.php?codigo=${encodeURIComponent(codigo)}`,
    );
    const a = data.activo;

    document.getElementById("qrModalEquipoTitulo").textContent =
      `Equipo QR: ${a.codigo}`;
    document.getElementById("qrModalEquipoInfo").innerHTML = `
      <strong>${escapeHtml(a.nombre)}</strong> (${escapeHtml(a.tipo)})<br>
      Marca/Modelo: ${escapeHtml(a.marca)} ${escapeHtml(a.modelo)} | Ubicación: ${escapeHtml(a.ubicacion)} | Estado: <strong>${escapeHtml(a.estado)}</strong>
    `;
    document.getElementById("formTicketQrDash").reset();
    document.getElementById("qrDashActivoCodigo").value = a.codigo;

    const hist = data.historial_tickets || [];
    document.getElementById("qrDashHistorial").innerHTML = hist.length
      ? hist
          .map(
            (t) => `
          <div class="border-bottom pb-2 mb-2">
            <strong>${escapeHtml(t.codigo_ticket)}</strong> <span class="badge bg-secondary">${escapeHtml(t.estado)}</span>
            <div>${escapeHtml(t.titulo)}</div>
            <small class="text-muted">${escapeHtml(t.prioridad)} | ${formatFecha(t.fecha_creacion)}</small>
          </div>
        `,
          )
          .join("")
      : '<p class="text-muted mb-0">Sin fallas registradas previamente.</p>';

    input.value = "";
    modalTicketQr.show();
    setTimeout(() => document.getElementById("qrDashTitulo").focus(), 250);
  } catch (err) {
    alert(err.message);
  }
}

document
  .getElementById("formTicketQrDash")
  .addEventListener("submit", async (e) => {
    e.preventDefault();
    try {
      await apiFetch("/tickets.php", {
        method: "POST",
        body: JSON.stringify({
          activo_codigo: document.getElementById("qrDashActivoCodigo").value,
          titulo: document.getElementById("qrDashTitulo").value.trim(),
          prioridad: document.getElementById("qrDashPrioridad").value,
          descripcion: document
            .getElementById("qrDashDescripcion")
            .value.trim(),
        }),
      });
      modalTicketQr.hide();
      await Promise.all([cargarTickets(), cargarDashboard()]);
    } catch (err) {
      alert(err.message);
    }
  });

function abrirModalNuevoActivo() {
  document.getElementById("formActivo").reset();
  document.getElementById("maModo").value = "POST";
  document.getElementById("maTitulo").textContent = "Nuevo Activo TI";
  document.getElementById("maCodigo").readOnly = false;
  modalActivo.show();
}

function abrirModalEditarActivo(a) {
  document.getElementById("maModo").value = "PUT";
  document.getElementById("maTitulo").textContent = `Editar ${a.codigo}`;
  document.getElementById("maCodigo").value = a.codigo;
  document.getElementById("maCodigo").readOnly = true;
  document.getElementById("maNombre").value = a.nombre;
  document.getElementById("maTipo").value = a.tipo;
  document.getElementById("maMarca").value = a.marca;
  document.getElementById("maModelo").value = a.modelo;
  document.getElementById("maSerie").value = a.serie;
  document.getElementById("maUbicacion").value = a.ubicacion;
  document.getElementById("maEstado").value = a.estado;
  modalActivo.show();
}

document.getElementById("formActivo").addEventListener("submit", async (e) => {
  e.preventDefault();
  const modo = document.getElementById("maModo").value;
  const payload = {
    codigo: document.getElementById("maCodigo").value.trim(),
    nombre: document.getElementById("maNombre").value.trim(),
    tipo: document.getElementById("maTipo").value.trim(),
    marca: document.getElementById("maMarca").value.trim(),
    modelo: document.getElementById("maModelo").value.trim(),
    serie: document.getElementById("maSerie").value.trim(),
    ubicacion: document.getElementById("maUbicacion").value.trim(),
    estado: document.getElementById("maEstado").value,
  };

  try {
    await apiFetch("/activos.php", {
      method: modo,
      body: JSON.stringify(payload),
    });
    modalActivo.hide();
    await Promise.all([cargarActivos(), cargarDashboard()]);
  } catch (err) {
    alert(err.message);
  }
});

async function eliminarActivo(codigo) {
  if (!confirm(`¿Eliminar el activo ${codigo}?`)) return;
  try {
    await apiFetch(`/activos.php?codigo=${encodeURIComponent(codigo)}`, {
      method: "DELETE",
    });
    await Promise.all([cargarActivos(), cargarDashboard()]);
  } catch (err) {
    alert(err.message);
  }
}
