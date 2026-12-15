let modalDetalle,
  ticketSeleccionado = null;

document.addEventListener("DOMContentLoaded", async () => {
  const user = await verificarSesion("usuario_final");
  if (!user) return;

  document.getElementById("userInfo").textContent =
    `${user.nombre} (${user.departamento})`;
  modalDetalle = new bootstrap.Modal(document.getElementById("modalDetalle"));

  // Permite disparar la busqueda al presionar Enter desde un escaner QR HID
  document.getElementById("qrInput").addEventListener("keydown", (e) => {
    if (e.key === "Enter") {
      e.preventDefault();
      buscarPorQr();
    }
  });

  await Promise.all([cargarSelectActivos(), cargarMisTickets()]);
});

async function cargarSelectActivos() {
  const data = await apiFetch("/activos.php");
  document.getElementById("tActivo").innerHTML = data.activos
    .map(
      (a) =>
        `<option value="${a.codigo}">${escapeHtml(a.codigo)} - ${escapeHtml(a.nombre)}</option>`,
    )
    .join("");
}

// Consulta el equipo por QR (codigo plano o URL) y muestra su historial reciente
async function buscarPorQr() {
  const raw = document.getElementById("qrInput").value.trim();
  const match = raw.match(/codigo=([^&\s]+)/i);
  const codigo = (match && match[1] ? decodeURIComponent(match[1]) : raw)
    .trim()
    .toUpperCase();
  const box = document.getElementById("infoEquipo");
  if (!codigo) return;

  try {
    const data = await apiFetch(
      `/activos.php?codigo=${encodeURIComponent(codigo)}`,
    );
    document.getElementById("tActivo").value = data.activo.codigo;

    const ultimos = (data.historial_tickets || [])
      .slice(0, 3)
      .map(
        (t) =>
          `<li>${escapeHtml(t.codigo_ticket)} (${escapeHtml(t.estado)}): ${escapeHtml(t.titulo)}</li>`,
      )
      .join("");

    box.innerHTML = `
      <strong>${escapeHtml(data.activo.nombre)}</strong> (${escapeHtml(data.activo.ubicacion)})<br>
      Historial de fallas previas: <strong>${data.historial_tickets.length}</strong>
      ${ultimos ? `<ul class="mb-0 mt-1 ps-3">${ultimos}</ul>` : ""}
    `;
    box.className = "alert alert-info py-2 small";
    document.getElementById("tTitulo").focus();
  } catch (err) {
    box.textContent = err.message;
    box.className = "alert alert-danger py-2 small";
  }
}

document.getElementById("formTicket").addEventListener("submit", async (e) => {
  e.preventDefault();
  try {
    await apiFetch("/tickets.php", {
      method: "POST",
      body: JSON.stringify({
        activo_codigo: document.getElementById("tActivo").value,
        titulo: document.getElementById("tTitulo").value.trim(),
        prioridad: document.getElementById("tPrioridad").value,
        descripcion: document.getElementById("tDescripcion").value.trim(),
      }),
    });
    e.target.reset();
    document.getElementById("infoEquipo").classList.add("d-none");
    await cargarMisTickets();
  } catch (err) {
    alert(err.message);
  }
});

async function cargarMisTickets() {
  const data = await apiFetch("/tickets.php");
  document.getElementById("tbodyMisTickets").innerHTML =
    data.tickets
      .map(
        (t) => `
    <tr>
      <td class="fw-bold">${escapeHtml(t.codigo_ticket)}</td>
      <td>${escapeHtml(t.activo_codigo)}</td>
      <td>${escapeHtml(t.titulo)}</td>
      <td>${escapeHtml(t.estado)}</td>
      <td>${renderSlaBadge(t.sla_detalle)}</td>
      <td><button class="btn btn-sm btn-outline-primary" onclick="verDetalle('${t.codigo_ticket}')">Ver</button></td>
    </tr>
  `,
      )
      .join("") ||
    '<tr><td colspan="6" class="text-center text-muted">Aún no tiene tickets.</td></tr>';
}

async function verDetalle(codigo) {
  const data = await apiFetch(
    `/tickets.php?codigo_ticket=${encodeURIComponent(codigo)}`,
  );
  const t = data.ticket;
  ticketSeleccionado = t.codigo_ticket;
  document.getElementById("mdTitulo").textContent =
    `${t.codigo_ticket} - ${t.titulo}`;
  document.getElementById("mdComentarios").innerHTML = (t.comentarios || [])
    .map(
      (c) => `
    <div class="mb-2 pb-2 border-bottom">
      <strong>${escapeHtml(c.autor_nombre)}</strong> <span class="text-muted">(${formatFecha(c.fecha)})</span>
      <div>${escapeHtml(c.mensaje)}</div>
    </div>
  `,
    )
    .join("");
  modalDetalle.show();
}

async function enviarComentarioUsuario() {
  const input = document.getElementById("mdNuevoComentario");
  const msg = input.value.trim();
  if (!msg) return;
  try {
    await apiFetch("/tickets.php", {
      method: "PATCH",
      body: JSON.stringify({
        codigo_ticket: ticketSeleccionado,
        comentario: msg,
      }),
    });
    input.value = "";
    await verDetalle(ticketSeleccionado);
  } catch (err) {
    alert(err.message);
  }
}
