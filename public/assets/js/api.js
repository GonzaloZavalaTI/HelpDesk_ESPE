const API_BASE = '../api';

async function apiFetch(endpoint, options = {}) {
  const config = {
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
    ...options,
  };

  const res = await fetch(`${API_BASE}${endpoint}`, config);
  const data = await res.json().catch(() => ({}));

  if (!res.ok) {
    const detalle = Array.isArray(data.detalles) ? ` (${data.detalles.join(' ')})` : '';
    throw new Error((data.error || `Error HTTP ${res.status}`) + detalle);
  }
  return data;
}

async function verificarSesion(rolEsperado = null) {
  try {
    const data = await apiFetch('/auth/me.php');
    const user = data.usuario;
    if (rolEsperado && user.rol !== rolEsperado) {
      window.location.href = user.rol === 'admin_tecnico' ? 'dashboard.html' : 'portal.html';
      return null;
    }
    return user;
  } catch {
    window.location.href = 'index.html';
    return null;
  }
}

async function cerrarSesion() {
  try {
    await apiFetch('/auth/logout.php', { method: 'POST' });
  } finally {
    window.location.href = 'index.html';
  }
}

function renderSlaBadge(sla) {
  if (!sla) return '<span class="badge bg-secondary">Sin SLA</span>';
  const color = ['verde', 'amarillo', 'rojo'].includes(sla.semaforo) ? sla.semaforo : 'verde';
  let tiempo = '';
  if (sla.minutos_restantes !== 0) {
    const absMin = Math.abs(sla.minutos_restantes);
    const h = Math.floor(absMin / 60);
    const m = absMin % 60;
    const prefijo = sla.minutos_restantes < 0 ? '-' : '';
    tiempo = ` (${prefijo}${h}h ${m}m)`;
  }
  return `<span class="sla-badge sla-${color}"><span class="sla-dot"></span>${sla.etiqueta}${tiempo}</span>`;
}

function formatFecha(iso) {
  if (!iso) return '—';
  return new Date(iso).toLocaleString('es-EC', {
    dateStyle: 'short',
    timeStyle: 'short',
  });
}

function escapeHtml(str = '') {
  return String(str)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');
}