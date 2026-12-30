/* ==========================================================================
   Step 3 · Gestión de gastos
   - Drop / pick CFDI 4.0 XML -> parse in-browser -> build a row
     (fecha, importe, emisor RFC+nombre, UUID), suggest an editable categoría.
   - Manual "sin factura" rows via the modal.
   - XML (and optional PDF) kept as base64 data URIs on each con-factura row,
     so Phase 5 can emit the per-gasto file attributes.
   - Live Con/Sin factura + Total tiles; search; delete.
   - Blocks "Siguiente" until there is at least one gasto.
   ========================================================================== */

export function initGastos(Lx) {
  const panel = document.querySelector('[data-step="gastos"]');
  if (!panel) return;

  // Category catalogs (client-defined):
  //  - con factura: keyed by the comprobación's Tipo de Gasto.
  //  - sin factura: one independent flat list (no tipo dependency).
  const RAW = window.LX_CATS || {};
  const CON = (RAW.con_factura && typeof RAW.con_factura === 'object') ? RAW.con_factura : {};
  const SIN = Array.isArray(RAW.sin_factura) ? RAW.sin_factura : [];
  const FALLBACK = ['HOTEL', 'TRANSPORTACION AEREA', 'ALIMENTOS', 'VARIOS'];

  // Centros de costos (code => label) for the per-invoice column.
  const CENTROS = (window.LX_CENTROS && typeof window.LX_CENTROS === 'object') ? window.LX_CENTROS : {};
  const centroDefault = () => (Lx.Wizard.state.viaje && Lx.Wizard.state.viaje.centro_costos) || '';

  const tipoGasto = () => (Lx.Wizard.state.viaje && Lx.Wizard.state.viaje.tipo_gasto) || '';
  const conList = () => CON[tipoGasto()] || Object.values(CON)[0] || FALLBACK;
  // Options for a given row: sin-factura -> flat list; con-factura -> tipo catalog.
  const catsFor = (r) => (r.tipo === 'sf' ? (SIN.length ? SIN : FALLBACK) : conList());

  let data = [];
  let ID = 0;
  let lastTipo = null;   // tracks the Tipo de Gasto the rows were categorized under

  const q  = (sel) => panel.querySelector(sel);
  const rowsEl   = q('#lxRows');
  const cardTh   = q('.js-card-col');
  const searchEl = q('#lxSearch');
  const dropEl   = q('#lxDrop');
  const xmlInput = q('#lxXmlInput');

  const money = Lx.money;
  const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const ivaOf = (r) => (r.tipo === 'cf' ? +(r.total - r.total / 1.16).toFixed(2) : 0);
  // Shared rounder — usado por parseCFDI y por evaluarReglas (RESICO ISR).
  const round2 = (n) => Math.round(n * 100) / 100;

  /* ---- tarjetas assigned to the logged-in employee (from the lookup) ---- */
  const cards = () => (Lx.Wizard.state.tarjetas || []).filter((t) => t && t.numero);
  // Full card label: name + number (+ type), so the whole card data is visible.
  const cardLabel = (c) => `${c.nombre} · ${c.numero || '—'}${c.tipo ? ` (${c.tipo})` : ''}`;
  function cardCell(r, cs) {
    if (cs.length === 1) {
      const c = cs[0];
      return `<td data-label="Tarjeta"><span class="lx-cardlbl" title="${esc(c.numero || '')}">${esc(cardLabel(c))}</span></td>`;
    }
    const opts = '<option value="">— selecciona tarjeta —</option>' +
      cs.map((c) => `<option value="${c.id}" ${String(r.tarjeta_id) === String(c.id) ? 'selected' : ''}>${esc(cardLabel(c))}</option>`).join('');
    return `<td data-label="Tarjeta"><select class="lx-tarjeta form-select form-select-sm lx-cardsel" data-id="${r.id}" aria-label="Tarjeta">${opts}</select></td>`;
  }

  /* ---- fiscal validation (Venvers, via the server-side proxy) ---- */
  const valCache = new Map(); // uuid -> normalized result (avoid re-registering a comprobante)

  /* ---- product classification (ClaveProdServ -> SAT catalog, via proxy) ---- */
  const clasifCache = new Map(); // code(8) -> { division, grupo, clase, clave, descripcion }

  // Classify every product code across `rows` in one batched call (uncached only),
  // then merge the official description + structure back onto each product.
  async function clasificarRows(rows) {
    const need = [...new Set(rows.flatMap((r) => (r.productos || []).map((p) => p.code)).filter(Boolean))]
      .filter((c) => !clasifCache.has(c));
    if (need.length) {
      try {
        const res = await Lx.http.post(window.LX_ROUTES.cfdiClasificar, { claves: need });
        Object.entries(res.map || {}).forEach(([k, v]) => clasifCache.set(k, v));
      } catch { /* non-blocking: products keep their locally-derived structure */ }
    }
    rows.forEach((r) => (r.productos || []).forEach((p) => {
      const c = clasifCache.get(p.code);
      if (c) {
        p.descripcion = c.descripcion || p.descripcion;
        p.division = c.division; p.grupo = c.grupo; p.clase = c.clase; p.clave = c.clave;
      }
    }));
  }

  function valCell(r) {
    const hasXml = r.tipo === 'cf' && !!r.xmlB64;
    if (!hasXml) return '<td data-label="Validación" class="lx-tnum"><span class="lx-val lx-val-na">N/A</span></td>';
    // Needs both files: without the PDF it can't go to Venvers (takes precedence).
    // Shown as the neutral "Pendiente" badge; the red PDF pill flags the missing file.
    if (!r.pdfB64) {
      return '<td data-label="Validación"><span class="lx-val lx-val-na" title="Adjunta el PDF para poder validar"><i class="fa-regular fa-clock"></i> Pendiente</span></td>';
    }
    const v = r.val || { status: 'idle' };
    if (v.status === 'loading') {
      return '<td data-label="Validación"><span class="lx-val lx-val-loading"><i class="fa-solid fa-spinner fa-spin"></i> Validando…</span></td>';
    }
    if (v.status === 'valido' || v.status === 'invalido' || v.status === 'no_validado') {
      const dup = v.data && v.data.duplicado;
      let cls, ico, txt, msg_class;
      if (v.status === 'valido') {
        cls = dup ? 'lx-val-ok' : 'lx-val-ok';
        ico = dup ? 'fa-circle-check' : 'fa-circle-check';
        txt = dup ? 'Factura válida' : 'Factura válida';
        msg_class = dup ? 'msg_danger' : '';
      } else if (v.status === 'no_validado') {
        // Service / license error (errorCode): the invoice wasn't actually checked.
        cls = 'lx-val-bad';
        ico = 'fa-circle-xmark';
        txt = 'Factura inválida';
        msg_class = '';
      } else {
        cls = 'lx-val-bad';
        ico = 'fa-circle-xmark';
        txt = 'Factura inválida';
        msg_class = '';
      }
      // Subtitle: the short Venvers message (full text in the tooltip + modal).
      const msg = (v.data && v.data.mensaje) || '';
      const sub = msg
        ? `<div class="lx-valmsg ${msg_class}" title="${esc((v.data && v.data.mensaje_full) || msg)}">${esc(msg)}</div>`
        : '';
      return `<td data-label="Validación"><button type="button" class="lx-val lx-valchip ${cls}" data-valshow="${r.id}" title="Ver detalle"><i class="fa-solid ${ico}"></i> ${txt}</button>${sub}</td>`;
    }
    if (v.status === 'error') {
      // Passive chip — re-validation happens only through "Validar todas".
      return `<td data-label="Validación"><span class="lx-val lx-valchip lx-val-bad" title="${esc(v.msg || 'Error')}"><i class="fa-solid fa-circle-exclamation"></i> Error</span></td>`;
    }
    // Idle: passive "Pendiente" chip (no row-level trigger; use "Validar todas").
    return `<td data-label="Validación"><span class="lx-val lx-val-na"><i class="fa-regular fa-clock"></i> Pendiente</span></td>`;
  }

  // A cleanly-validated invoice (válido, not duplicado) is locked and cannot be removed.
  const isLocked = (r) => !!(r.val && r.val.status === 'valido' && !(r.val.data && r.val.data.duplicado));

  async function validarRow(id, { silent = false } = {}) {
    const r = data.find((x) => String(x.id) === String(id));
    if (!r || r.tipo !== 'cf' || !r.xmlB64) return null;

    // Both files required: no PDF -> can't validate with Venvers.
    if (!r.pdfB64) {
      r.val = { status: 'falta_pdf' };
      if (!silent) Lx.toast.error('Adjunta el PDF de la factura para poder validarla.');
      render();
      return { faltaPdf: true };
    }

    if (r.uuid && valCache.has(r.uuid)) {
      const cached = valCache.get(r.uuid);
      r.val = { status: cached.status, data: cached };
      render(); return null;
    }

    r.val = { status: 'loading' }; render();
    try {
      const res = await Lx.http.post(window.LX_ROUTES.cfdiValidar, { xmlB64: r.xmlB64, pdfB64: r.pdfB64 || '', uuid: r.uuid || '' });
      const st = ['valido', 'invalido', 'no_validado'].includes(res.status) ? res.status : 'invalido';
      r.val = { status: st, data: res };
      // Don't cache a service/license error — it's transient (fix it and retry).
      if (r.uuid && st !== 'no_validado') valCache.set(r.uuid, res);
      render(); return null;
    } catch (e) {
      r.val = { status: 'error', msg: e.message || 'No se pudo validar.' };
      if (!silent) Lx.toast.error(e.message || 'No se pudo validar el comprobante.');
      render(); return e;
    }
  }

  async function validarTodas() {
    const cf = data.filter((r) => r.tipo === 'cf' && r.xmlB64 && !r.noRegistrable);
    if (!cf.length) { Lx.toast.ok('No hay facturas por validar.'); return; }

    // Rows missing their PDF can't be fiscally validated — flag + warn once.
    // (Products still get classified: that comes from the XML, not the PDF.)
    const sinPdf = cf.filter((r) => !r.pdfB64);
    if (sinPdf.length) {
      sinPdf.forEach((r) => { if (!r.val || r.val.status !== 'loading') r.val = { status: 'falta_pdf' }; });
      render();
      Lx.toast.error(`${sinPdf.length} factura(s) sin PDF: adjunta el PDF para validarlas fiscalmente.`);
    }

    const pend = cf.filter((r) => r.pdfB64 &&
      (!r.val || ['idle', 'error', 'no_validado', 'falta_pdf'].includes(r.val.status)));

    const btn = panel.querySelector('#btnValidarTodas');
    let firstErr = null;
    let i = 0;
    const worker = async () => {
      while (i < pend.length) {
        const r = pend[i++];
        const err = await validarRow(r.id, { silent: true });
        if (err && !firstErr) firstErr = err;
      }
    };

    // Fiscal validation (Venvers) + product classification run together.
    await Lx.loading.button(btn, () => Promise.all([
      clasificarRows(cf),
      worker(), worker(), worker(),
    ]));

    render();
    if (firstErr) Lx.toast.error(firstErr.message || 'Algunos comprobantes no se pudieron validar.');
    else if (!pend.length && !sinPdf.length) Lx.toast.ok('Facturas validadas y productos clasificados.');
  }

  const VAL_IC = { ok: 'fa-circle-check ic-ok', fail: 'fa-circle-xmark ic-fail', na: 'fa-minus ic-na' };

  // Switch the detail modal to a tab ('validacion' | 'productos').
  function setModalTab(name) {
    panel.querySelectorAll('.lx-mtab').forEach((t) => t.classList.toggle('is-on', t.dataset.mtab === name));
    panel.querySelectorAll('[data-mpane]').forEach((p) => { p.hidden = p.dataset.mpane !== name; });
  }

  // Tab 2 · products summary (classification from the CFDI conceptos).
  function renderProductos(r) {
    const host  = panel.querySelector('#valProductos');
    const badge = panel.querySelector('#valProdCount');
    const prods = (r && r.productos) || [];
    if (badge) { badge.hidden = prods.length === 0; badge.textContent = String(prods.length); }
    if (!host) return;
    if (!prods.length) {
      host.innerHTML = '<div class="lx-prod-empty">Esta factura no tiene conceptos con ClaveProdServ para clasificar.</div>';
      return;
    }
    host.innerHTML = `<table class="lx-prod"><thead><tr>
        <th>Código</th><th>Concepto</th><th>Div·Gru·Cla·Cve</th><th>Descripción SAT</th>
      </tr></thead><tbody>` +
      prods.map((p) => `<tr>
        <td class="lx-prod-code">${esc(p.code)}</td>
        <td>${esc(p.concepto || '—')}</td>
        <td class="lx-prod-dgcc">${esc(p.division)}·${esc(p.grupo)}·${esc(p.clase)}·${esc(p.clave)}</td>
        <td class="lx-prod-desc">${esc(p.descripcion || '—')}</td>
      </tr>`).join('') + '</tbody></table>';
  }

  // Tab 3 · reglas / advertencias (no bloquean; para revisión del Revisor).
  function renderReglas(r) {
    const host  = panel.querySelector('#valReglas');
    const badge = panel.querySelector('#valReglasCount');
    const adv = (r && r.advertencias) || [];
    if (badge) { badge.hidden = adv.length === 0; badge.textContent = String(adv.length); }
    if (!host) return;
    if (!adv.length) {
      host.innerHTML = '<div class="lx-prod-empty">Sin advertencias: el CFDI cumple las reglas configuradas.</div>';
      return;
    }
    const intro = r.noRegistrable
      ? '<div class="lx-regla-nota">Este comprobante <b>no se registrará</b> (se excluye del envío).</div>'
      : '<div class="lx-regla-nota">Advertencias para que el Revisor valide; <b>no bloquean</b> la carga.</div>';
    host.innerHTML = intro + adv.map((a) => `
      <div class="lx-valrow">
        <i class="fa-solid fa-triangle-exclamation" style="color:#936711"></i>
        <div><div class="vn">${esc(a.texto)} <small style="color:var(--lx-faint)">· ${esc(a.codigo)}</small></div></div>
      </div>`).join('');
  }

  function showValidacion(id, tab) {
    const r = data.find((x) => String(x.id) === String(id));
    if (!r) return;

    // Tab 1 · Venvers fiscal validation.
    const head = panel.querySelector('#valHead');
    const body = panel.querySelector('#valBody');
    const d = (r.val && r.val.data) || null;
    if (d) {
      let chipCls, chipTxt;
      if (d.status === 'valido') {
        chipCls = d.duplicado ? 'lx-val-warn' : 'lx-val-ok';
        chipTxt = 'Factura válida';
      } else {
        chipCls = 'lx-val-bad';
        chipTxt = d.status === 'no_validado' ? 'Factura inválida' : 'No válido';
      }
      const detalle = d.mensaje_full || d.mensaje || '';
      head.innerHTML = `<span class="lx-valchip ${chipCls}">${esc(chipTxt)}</span>
        ${detalle ? `<div class="mt-2" style="font-size:.82rem;color:var(--lx-muted)">${esc(detalle)}</div>` : ''}`;
      body.innerHTML = (d.checks || []).map((c) => `
        <div class="lx-valrow">
          <i class="fa-solid ${VAL_IC[c.estado] || VAL_IC.na}"></i>
          <div><div class="vn">${esc(c.validacion)} <small style="color:var(--lx-faint)">· ${esc(c.codigo)}</small></div>
            ${c.explicacion ? `<div class="vd">${esc(c.explicacion)}</div>` : ''}</div>
        </div>`).join('');
    } else {
      head.innerHTML = '<span class="lx-val lx-val-na">Sin validación fiscal todavía. Usa «Validar facturas».</span>';
      body.innerHTML = '';
    }

    // Tab 2 · products.
    renderProductos(r);

    // Tab 3 · reglas / advertencias.
    renderReglas(r);

    setModalTab(tab === 'reglas' ? 'reglas' : 'validacion');
    Lx.modal.show('modalValidacion');
  }

  // Wire the modal tabs once.
  panel.querySelectorAll('.lx-mtab').forEach((t) =>
    t.addEventListener('click', () => setModalTab(t.dataset.mtab)));

  /* ---- categoría auto-suggest (demo heuristic; real map in config/smartker.php) ---- */
  function suggest(name, rfc) {
    const s = ((name || '') + ' ' + (rfc || '')).toUpperCase();
    if (/AERO|VUELA|VOLARIS|AEROVIAS|AEROENLACES|VIVA|INTERJET|ABC AEROLINEAS/.test(s)) return pick('AEREA');
    if (/HOTEL|HOTELERA|POSADAS|INN|FIESTA|CITY CENTER|GALERIAS/.test(s))              return pick('HOTEL');
    if (/TAXI|UBER|DIDI|CABIFY/.test(s))                                                return pick('TAXI');
    if (/CASETA|AUTOPISTA|CAPUFE|IAVE|PASE|PEAJE/.test(s))                              return pick('CASETA');
    if (/AUTOBUS|\bADO\b|ESTACIONAMIENTO|PARKING|PENSION|ESTRELLA/.test(s))             return pick('AUTOBUS');
    if (/RESTAUR|ALIMENT|CAFE|COMEDOR|TAQUE|COCINA/.test(s))                            return pick('ALIMENT');
    return '';
  }
  // Match a keyword to an entry in the active con-factura catalog (auto-suggest for XML rows).
  const pick = (kw) => conList().find((c) => c.toUpperCase().includes(kw)) || '';

  /* ---- file helpers ---- */
  const fileToDataUri = (file) => new Promise((res, rej) => {
    const r = new FileReader();
    r.onload = () => res(r.result);
    r.onerror = rej;
    r.readAsDataURL(file);
  });
  const dataUriToText = (uri) => {
    const b64 = (uri.split(',')[1]) || '';
    const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
    return new TextDecoder('utf-8').decode(bytes);
  };

  /* ---- XML ↔ PDF pairing by CONTENT (folio fiscal / UUID) ----
     The PDF's text layer is read server-side (smalot/pdfparser) to pull its
     UUID, which is matched against the XML row's UUID — so the pairing IS the
     integrity check (a PDF only attaches to the invoice it actually belongs to).
     When the PDF has no readable text (scanned/flattened), we fall back to the
     filename basename and flag the row "no verificado". PDFs dropped before
     their XML wait in `pendingPdfs`, keyed "uuid:<UUID>" or "name:<basename>". */
  const pendingPdfs = new Map();
  const baseName = (n) => String(n || '').replace(/\.[^.]+$/, '').trim().toLowerCase();
  const upUuid = (u) => String(u || '').toUpperCase();

  const UUID_RE = /[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/;

  // Pull a UUID out of extracted PDF text. pdf.js tends to split tokens with
  // stray spaces, so retry on a whitespace-stripped copy before giving up.
  function uuidFromText(text) {
    if (!text) return null;
    let m = UUID_RE.exec(text);
    if (!m) m = UUID_RE.exec(text.replace(/\s+/g, ''));
    return m ? m[0].toUpperCase() : null;
  }

  // pdf.js, lazily loaded (code-split): the library is only fetched the first
  // time a PDF is dropped, so it stays off the initial page load.
  let pdfjsP = null;
  function loadPdfjs() {
    if (!pdfjsP) {
      pdfjsP = import('pdfjs-dist').then(async (lib) => {
        const workerUrl = (await import('pdfjs-dist/build/pdf.worker.min.mjs?url')).default;
        lib.GlobalWorkerOptions.workerSrc = workerUrl;
        return lib;
      });
    }
    return pdfjsP;
  }

  function dataUriToBytes(uri) {
    const bin = atob(String(uri).split(',')[1] || '');
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return bytes;
  }

  // Client-side text extraction via pdf.js. Returns the full text or null.
  async function clientPdfText(uri) {
    let doc = null;
    try {
      const pdfjs = await loadPdfjs();
      doc = await pdfjs.getDocument({ data: dataUriToBytes(uri) }).promise;
      let text = '';
      for (let p = 1; p <= doc.numPages; p++) {
        const page = await doc.getPage(p);
        const tc = await page.getTextContent();
        text += ' ' + tc.items.map((i) => i.str).join(' ');
      }
      return text;
    } catch { return null; }
    finally { if (doc) { try { doc.destroy(); } catch {} } }
  }

  // Server-side fallback (smalot/pdfparser): extracts UUID and, if absent, checks
  // whether any candidate folio appears in the text. Returns { ok, uuid } or
  // { ok:false, reason, folio }.
  async function extractPdfUuid(uri, folios = []) {
    try { return await Lx.http.post(window.LX_ROUTES.cfdiPdfUuid, { pdfB64: uri, folios }); }
    catch { return { ok: false, reason: 'error' }; }
  }

  // Folio-match candidates for a row: Serie+Folio combos (distinctive, any length)
  // plus the bare Folio only when it's long enough to be safe on its own.
  function folioCandidates(row) {
    const f = String(row.cfdiFolio || '').trim();
    if (!f) return [];
    const s = String(row.cfdiSerie || '').trim();
    const out = [];
    if (s) { out.push(s + f, s + '-' + f, s + ' ' + f); }
    if (f.length >= 3) out.push(f);
    return out;
  }
  // True if the row's folio can be found in the PDF text. Strategies, safest first:
  //  1) next to a "Folio" label (handles "Folio: 27", safe for short folios);
  //  2) Serie+Folio combos (distinctive);
  //  3) the bare folio as a bounded token, only when it's long enough (≥3).
  function folioInText(text, row) {
    const f = String(row.cfdiFolio || '').trim();
    if (!f) return false;
    const esc = f.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    // "folio" label (but not "Folio Fiscal", which precedes the UUID) + value.
    if (new RegExp('folio[^0-9A-Za-z]{0,12}' + esc + '([^0-9A-Za-z]|$)', 'i').test(text)) return true;
    for (const c of folioCandidates(row)) {
      const e = c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      if (new RegExp('(^|[^0-9A-Za-z])' + e + '([^0-9A-Za-z]|$)', 'i').test(text)) return true;
    }
    return false;
  }

  async function setRowPdf(r, file, uri, verified) {
    try {
      r.pdfB64 = uri || await fileToDataUri(file);
      r.pdfName = file.name;
      r.pdfVerificado = verified;
    } catch {}
  }

  /* Take in one PDF: extract its UUID, match it to an XML row by folio fiscal
     (or to `preferRow` from the modal), else filename-fallback, else park it. */
  async function intakePdf(file, preferRow = null) {
    let uri;
    try { uri = await fileToDataUri(file); }
    catch { Lx.toast.error(`No se pudo leer ${file.name}.`); return; }

    const unmatched = () => data.filter((x) => x.tipo === 'cf' && !x.pdfB64);

    // Read the PDF text in the browser (pdf.js). Derive the UUID from it.
    const text = await clientPdfText(uri);
    let uuid = text ? uuidFromText(text) : null;
    let serverFolio = null;
    // Server (smalot) only when the browser couldn't read any text.
    if (!uuid && text === null) {
      const cand = unmatched().map((x) => String(x.cfdiFolio || '').trim()).filter((f) => f.length >= 3);
      const ext = await extractPdfUuid(uri, cand);
      if (ext && ext.ok && ext.uuid) uuid = upUuid(ext.uuid);
      else if (ext && ext.folio) serverFolio = String(ext.folio);
    }

    // --- Pass 1: UUID (folio fiscal) — the strongest signal. ---
    if (uuid) {
      const u = uuid;
      const r = data.find((x) => x.tipo === 'cf' && !x.pdfB64 && upUuid(x.uuid) === u);
      if (r) { await setRowPdf(r, file, uri, true); render(); return; }
      if (preferRow && upUuid(preferRow.uuid) !== u) {
        Lx.toast.error(`${file.name}: el folio fiscal del PDF no corresponde al XML.`);
        return;
      }
      pendingPdfs.set('uuid:' + u, { file, uri, verified: true });
      Lx.toast(`${file.name}: PDF en espera de su XML (se empareja por folio fiscal).`);
      return;
    }

    // --- Pass 2: Folio (atributo Folio del CFDI) — fallback si falla el UUID. ---
    let byFolio = null;
    if (preferRow) {
      if ((text && folioInText(text, preferRow)) ||
          (serverFolio && String(preferRow.cfdiFolio || '').trim() === serverFolio)) {
        byFolio = preferRow;
      }
    } else if (text) {
      const hits = unmatched().filter((x) => folioInText(text, x));
      if (hits.length === 1) byFolio = hits[0];   // único => sin ambigüedad
    } else if (serverFolio) {
      const hits = unmatched().filter((x) => String(x.cfdiFolio || '').trim() === serverFolio);
      if (hits.length === 1) byFolio = hits[0];
    }
    if (byFolio) {
      await setRowPdf(byFolio, file, uri, true); render();
      Lx.toast(`${file.name}: emparejado por folio del CFDI.`);
      return;
    }

    // --- Pass 3: filename fallback (sin verificar). ---
    const bn = baseName(file.name);
    const target = preferRow
      || data.find((x) => x.tipo === 'cf' && !x.pdfB64 && baseName(x.xmlName) === bn);
    if (target) {
      await setRowPdf(target, file, uri, false); render();
      Lx.toast.error(`${file.name}: adjuntado por nombre (no se pudo verificar por folio fiscal ni folio).`);
      return;
    }
    pendingPdfs.set('name:' + bn, { file, uri, verified: false });
    Lx.toast(`${file.name}: PDF en espera de su XML (sin folio; se empareja por nombre).`);
  }

  // When a new XML row is created, pull a waiting PDF that matches it (UUID first, then name).
  async function drainPendingFor(r) {
    const keys = ['uuid:' + upUuid(r.uuid), 'name:' + baseName(r.xmlName)];
    for (const key of keys) {
      if (pendingPdfs.has(key)) {
        const v = pendingPdfs.get(key);
        pendingPdfs.delete(key);
        await setRowPdf(r, v.file, v.uri, v.verified);
        return;
      }
    }
  }

  /* ---- CFDI 4.0 parse ---- */
  const localEls = (doc, name) => [...doc.getElementsByTagName('*')].filter((e) => e.localName === name);
  function parseCFDI(text) {
    const doc = new DOMParser().parseFromString(text, 'application/xml');
    if (doc.querySelector('parsererror')) throw { bad: true };
    const comp = localEls(doc, 'Comprobante')[0];
    if (!comp) throw { bad: true };
    const ver = comp.getAttribute('Version') || comp.getAttribute('version');
    if (ver !== '4.0') throw { v: ver || '¿?' };
    const em  = localEls(doc, 'Emisor')[0];
    const tfd = localEls(doc, 'TimbreFiscalDigital')[0];

    // Impuestos — IVA trasladado (002), IVA retenido (002), ISR retenido (001).
    // Prefer the comprobante-level <Impuestos> totals; fall back to concepto-level.
    const num = (v) => parseFloat(v || '0') || 0;
    const allImp = localEls(doc, 'Impuestos');
    const topImp = allImp.filter((n) => n.parentNode && n.parentNode.localName === 'Comprobante');
    const scope  = topImp.length ? topImp : allImp;
    let ivaTras = 0, ivaRet = 0, isrRet = 0;
    for (const imp of scope) {
      for (const t of localEls(imp, 'Traslado')) {
        if ((t.getAttribute('Impuesto') || '') === '002') ivaTras += num(t.getAttribute('Importe'));
      }
      for (const r of localEls(imp, 'Retencion')) {
        const code = r.getAttribute('Impuesto') || '';
        if (code === '002') ivaRet += num(r.getAttribute('Importe'));
        else if (code === '001') isrRet += num(r.getAttribute('Importe'));
      }
    }

    // Conceptos -> productos (ClaveProdServ + Descripción). The 8-digit code
    // encodes división|grupo|clase|clave (2-2-2-2); the official SAT descripción
    // is filled later by the classifier. Deduped by code within the invoice.
    const productos = [];
    const seenCode = new Set();
    for (const c of localEls(doc, 'Concepto')) {
      const raw = (c.getAttribute('ClaveProdServ') || '').replace(/\D/g, '');
      if (!raw) continue;
      const code = raw.slice(0, 8).padStart(8, '0');
      if (seenCode.has(code)) continue;
      seenCode.add(code);
      productos.push({
        code,
        concepto: (c.getAttribute('Descripcion') || '').trim(),
        division: code.slice(0, 2), grupo: code.slice(2, 4),
        clase: code.slice(4, 6), clave: code.slice(6, 8),
        descripcion: '',
      });
    }

    const rec = localEls(doc, 'Receptor')[0] || null;

    return {
      total:          num(comp.getAttribute('Total')),
      subtotal:       num(comp.getAttribute('SubTotal')),
      iva_trasladado: round2(ivaTras),
      iva_retenido:   round2(ivaRet),
      isr_retenido:   round2(isrRet),
      fecha: (comp.getAttribute('Fecha') || '').slice(0, 10),
      co:    em?.getAttribute('Nombre') || '(emisor s/n)',
      rfc:   em?.getAttribute('Rfc') || '',
      uuid:  tfd?.getAttribute('UUID') || '',
      cfdiFolio: (comp.getAttribute('Folio') || '').trim(),
      cfdiSerie: (comp.getAttribute('Serie') || '').trim(),
      productos,
      // Atributos para las reglas de advertencia (Fase 2).
      tipoComprobante: (comp.getAttribute('TipoDeComprobante') || '').trim().toUpperCase(),
      metodoPago:      (comp.getAttribute('MetodoPago') || '').trim().toUpperCase(),
      formaPago:       (comp.getAttribute('FormaPago') || '').trim(),
      moneda:          (comp.getAttribute('Moneda') || '').trim().toUpperCase(),
      version:         (comp.getAttribute('Version') || comp.getAttribute('version') || '').trim(),
      regimenEmisor:   (em?.getAttribute('RegimenFiscal') || '').trim(),
      usoCfdi:         (rec?.getAttribute('UsoCFDI') || '').trim().toUpperCase(),
      receptorRfc:     (rec?.getAttribute('Rfc') || '').trim().toUpperCase(),
      receptorNombre:  (rec?.getAttribute('Nombre') || '').trim(),
    };
  }

  /* ---- Reglas de advertencia (Fase 2): no bloquean; marcan el renglón ----
     Devuelve { advertencias:[{codigo,texto}], noRegistrable }. Lee window.LX_REGLAS. */
  function evaluarReglas(x) {
    const R = window.LX_REGLAS || {};
    const adv = [];
    const tipos = R.tipos_comprobante || ['I', 'E'];
    const noReg = !!x.tipoComprobante && !tipos.includes(x.tipoComprobante);
    if (noReg) {
      adv.push({ codigo: 'TIPO', texto: `Tipo de comprobante "${x.tipoComprobante}" no registrable (solo ${tipos.join(' / ')}). No se registrará.` });
      return { advertencias: adv, noRegistrable: true };
    }
    if ((R.metodo_pago || []).length && x.metodoPago && !R.metodo_pago.includes(x.metodoPago))
      adv.push({ codigo: 'METODO_PAGO', texto: `Método de pago ${x.metodoPago} (se esperaba ${R.metodo_pago.join('/')}).` });
    if ((R.uso_cfdi || []).length && x.usoCfdi && !R.uso_cfdi.includes(x.usoCfdi))
      adv.push({ codigo: 'USO_CFDI', texto: `Uso de CFDI ${x.usoCfdi} (se esperaba ${R.uso_cfdi.join('/')}).` });
    if ((R.forma_pago || []).length && x.formaPago && !R.forma_pago.includes(x.formaPago))
      adv.push({ codigo: 'FORMA_PAGO', texto: `Forma de pago ${x.formaPago} no está en la lista aceptada.` });
    if ((R.regimen_emisor_excluir || []).includes(x.regimenEmisor))
      adv.push({ codigo: 'REGIMEN_605', texto: `Régimen del emisor ${x.regimenEmisor} (Sueldos y salarios): revisar/excluir.` });
    if (x.moneda && R.moneda_normal && x.moneda !== R.moneda_normal) {
      if ((R.moneda || []).includes(x.moneda))
        adv.push({ codigo: 'MONEDA_TC', texto: `Moneda ${x.moneda}: considerar el tipo de cambio (TC) pactado.` });
      else
        adv.push({ codigo: 'MONEDA', texto: `Moneda ${x.moneda} no aceptada (solo ${(R.moneda || []).join('/')}).` });
    }
    if ((R.cfdi_version || []).length && x.version && !R.cfdi_version.includes(x.version))
      adv.push({ codigo: 'VERSION', texto: `Versión CFDI ${x.version} (se esperaba ${R.cfdi_version.join('/')}).` });
    const razon = (R.razon_receptor || {})[x.receptorRfc];
    if (razon && x.receptorNombre && x.receptorNombre.toUpperCase() !== String(razon).toUpperCase())
      adv.push({ codigo: 'RAZON_RECEPTOR', texto: `Razón social del receptor "${x.receptorNombre}" (se esperaba "${razon}").` });
    // RESICO: Persona Física (RFC 13) + régimen 626 => retención ISR 1.25% del
    // subtotal. Se calcula y se registra (override), y se avisa al Revisor.
    const resicoReg = R.regimen_resico || '626';
    const tasa = (typeof R.isr_resico_tasa === 'number') ? R.isr_resico_tasa : 0.0125;
    if ((x.rfc || '').length === 13 && x.regimenEmisor === resicoReg) {
      const isr = round2((+x.subtotal || 0) * tasa);
      x.isr_retenido = isr;   // registrar: fluye a la póliza, los totales y el envío
      adv.push({ codigo: 'ISR_RESICO', texto: `Emisor RESICO (PF, régimen ${resicoReg}): se registró retención ISR ${(tasa * 100).toFixed(2)}% = ${money(isr)}.` });
    }
    return { advertencias: adv, noRegistrable: false };
  }

  async function addFromXmlFile(file, pdfFile = null) {
    let uri;
    try { uri = await fileToDataUri(file); }
    catch { Lx.toast.error(`No se pudo leer ${file.name}.`); return; }

    let x;
    try { x = parseCFDI(dataUriToText(uri)); }
    catch (err) {
      if (err && err.v) Lx.toast.error(`CFDI ${err.v} no soportado. Se requiere CFDI 4.0.`);
      else Lx.toast.error(`${file.name}: XML no válido o no es un CFDI.`);
      return;
    }

    // Reject a CFDI already captured in this list (same UUID) — no duplicate rows.
    if (x.uuid && data.some((r) => r.tipo === 'cf' && r.uuid &&
        String(r.uuid).toUpperCase() === String(x.uuid).toUpperCase())) {
      Lx.toast.error(`${file.name}: esta factura ya está en la lista (UUID repetido).`);
      return;
    }

    const cat = suggest(x.co, x.rfc);
    const reglas = evaluarReglas(x);
    const row = {
      id: ++ID, tipo: 'cf', ...x, cat, auto: !!cat,
      justificacion: '', xmlName: file.name, xmlB64: uri, pdfName: null, pdfB64: null,
      advertencias: reglas.advertencias, noRegistrable: reglas.noRegistrable,
    };
    data.push(row);
    if (reglas.noRegistrable) {
      Lx.toast.error(`${file.name}: tipo de comprobante "${x.tipoComprobante}" — no se registrará.`);
    } else if (reglas.advertencias.length) {
      Lx.toast(`${file.name}: ${reglas.advertencias.length} advertencia(s) para revisión.`);
    }
    await drainPendingFor(row);     // a PDF dropped earlier may match by folio/name
    render();
    Lx.toast.ok(`${file.name}: ${money(x.total)} — ${x.co}`);

    // Explicit PDF from the modal: pair it to this row (verified by folio).
    if (pdfFile) await intakePdf(pdfFile, row);
  }

  // Intake handler: XMLs first (so their rows exist), then PDFs matched by
  // folio fiscal (UUID). Pairing is content-based; filename is only a fallback.
  async function readFiles(fileList) {
    const files = [...fileList];
    const isXml = (f) => /\.xml$/i.test(f.name) || f.type.includes('xml');
    const isPdf = (f) => /\.pdf$/i.test(f.name) || f.type === 'application/pdf';

    const xmls = files.filter(isXml);
    const pdfs = files.filter(isPdf);

    for (const xf of xmls) await addFromXmlFile(xf);
    for (const pf of pdfs) await intakePdf(pf);

    const ignored = files.length - xmls.length - pdfs.length;
    if (ignored > 0) Lx.toast.error('Se ignoraron archivos que no son XML ni PDF.');
  }

  /* ---- render ---- */
  function render() {
    const needle = searchEl.value.trim().toLowerCase();
    const list = data.filter((r) => !needle ||
      ((r.co + r.rfc + r.cat).toLowerCase().includes(needle)));

    const cs = cards();
    // Show the Tarjeta column only when there's a real choice (more than one card).
    const showCard = cs.length > 1;
    if (cardTh) cardTh.hidden = !showCard;
    // One card -> auto-assign the same card to every row.
    if (cs.length === 1) data.forEach((r) => {
      if (!r.tarjeta_id) { r.tarjeta_id = cs[0].id; r.tarjeta_nombre = cs[0].nombre; r.tarjeta_numero = cs[0].numero; }
    });
    // Default each row's centro de costos to the trip's centro (editable per row).
    const centroDef = centroDefault();
    if (centroDef) data.forEach((r) => { if (!r.centro_costos) r.centro_costos = centroDef; });

    rowsEl.innerHTML = list.length ? list.map((r) => {
      const catList = catsFor(r);
      const offList = r.cat && !catList.includes(r.cat);
      const opts = (r.cat
          ? (offList ? `<option value="${esc(r.cat)}" selected>${esc(r.cat)}</option>` : '')
          : '<option value="" selected>— selecciona —</option>') +
        catList.map((c) => `<option ${c === r.cat ? 'selected' : ''}>${esc(c)}</option>`).join('');
      // Centro de costos options (editable per invoice).
      const centroOpts = '<option value="">— centro —</option>' +
        Object.entries(CENTROS).map(([code, label]) =>
          `<option value="${esc(code)}" ${String(r.centro_costos) === String(code) ? 'selected' : ''}>${esc(label)}</option>`).join('');
      // Parsed taxes from the CFDI (fall back to the derived IVA when absent).
      const ivaVal = r.tipo === 'cf' ? (r.iva_trasladado != null ? r.iva_trasladado : ivaOf(r)) : null;
      const isrVal = r.tipo === 'cf' ? (r.isr_retenido != null ? r.isr_retenido : 0) : null;
      // PDF pill: green when paired+verified by folio, amber when attached by
      // name (folio not verifiable), red when missing.
      const pdfCls = !r.pdfB64 ? 'lx-pill--danger'
        : (r.pdfVerificado === false ? 'lx-pill--unver' : 'lx-pill--cf');
      const pdfTitle = !r.pdfB64 ? 'Sin PDF'
        : (r.pdfVerificado === false ? `${r.pdfName || 'PDF'} — adjuntado por nombre (folio no verificado)` : (r.pdfName || 'PDF'));
      const pdfTxt = r.pdfB64 && r.pdfVerificado === false ? 'PDF ⚠' : 'PDF';
      // Fase 2: píldora de advertencias / no-registrable (abre el modal en "Reglas").
      const nAdv = (r.advertencias || []).length;
      const advPill = r.noRegistrable
        ? `<button type="button" class="lx-pill lx-pill--danger" data-valshow="${r.id}" data-valtab="reglas" title="No se registrará (tipo de comprobante)"><i class="fa-solid fa-ban"></i> No se registra</button>`
        : (nAdv ? `<button type="button" class="lx-pill lx-pill--unver" data-valshow="${r.id}" data-valtab="reglas" title="${nAdv} advertencia(s) para revisión"><i class="fa-solid fa-triangle-exclamation"></i> ${nAdv} advertencia${nAdv > 1 ? 's' : ''}</button>` : '');
      const chips = r.tipo === 'cf' ? `
        <div class="mt-1 d-flex gap-1 flex-wrap">
          <span class="lx-pill lx-pill--cf" title="${esc(r.xmlName || '')}"><i class="fa-solid fa-code"></i> XML</span>
          <span class="lx-pill ${pdfCls}" title="${esc(pdfTitle)}"><i class="fa-regular fa-file-pdf"></i> ${pdfTxt}</span>
          ${advPill}
        </div>` : '';
      return `<tr>
        <td data-label="Tipo"><span class="lx-pill ${r.tipo === 'cf' ? 'lx-pill--cf' : 'lx-pill--sf'}">
          <i class="fa-solid ${r.tipo === 'cf' ? 'fa-circle-check' : 'fa-circle'}"></i>
          ${r.tipo === 'cf' ? 'Con factura' : 'Sin factura'}</span></td>
        <td data-label="Fecha" class="lx-tnum">${esc(r.fecha)}</td>
        <td data-label="Emisor"><span class="lx-co">${esc(r.co)}${r.rfc ? `<small>${esc(r.rfc)}</small>` : ''}</span>
          ${r.uuid ? `<div class="lx-uuid">${esc(r.uuid)}</div>` : ''}${chips}</td>
        <td data-label="Categoría">
          <select class="lx-cat ${r.auto ? 'is-auto' : ''}" data-id="${r.id}" aria-label="Categoría">${opts}</select>
          ${r.auto ? '<div class="lx-autobadge"><i class="fa-solid fa-wand-magic-sparkles"></i> auto</div>' : ''}</td>
        <td data-label="Centro de costos"><select class="lx-centro form-select form-select-sm lx-centrosel" data-id="${r.id}" aria-label="Centro de costos">${centroOpts}</select></td>
        ${showCard ? cardCell(r, cs) : ''}
        <td data-label="Importe" class="lx-num">${money(r.total)}</td>
        <td data-label="IVA" class="lx-num" style="color:var(--lx-muted)">${ivaVal == null ? '—' : money(ivaVal)}</td>
        <td data-label="ISR Ret." class="lx-num" style="color:var(--lx-muted)">${isrVal == null ? '—' : money(isrVal)}</td>
        ${valCell(r)}
        <td class="lx-actcell">${isLocked(r)
          ? '<span class="lx-del is-locked" title="Comprobante validado: no se puede eliminar"><i class="fa-solid fa-lock"></i></span>'
          : `<button type="button" class="lx-del" data-del="${r.id}" aria-label="Eliminar"><i class="fa-solid fa-trash-can"></i></button>`}</td>
      </tr>`;
    }).join('') : `<tr><td colspan="${showCard ? 11 : 10}" class="lx-empty">Aún no hay gastos. Arrastra un XML o agrega un gasto sin factura.</td></tr>`;

    totals();
    panel.querySelector('[data-tile="count"]').textContent = `${data.length} ${data.length === 1 ? 'gasto' : 'gastos'}`;
  }

  function totals() {
    const cf = data.filter((r) => r.tipo === 'cf');
    const sf = data.filter((r) => r.tipo === 'sf');
    const cfSum = cf.reduce((a, r) => a + r.total, 0);
    const sfSum = sf.reduce((a, r) => a + r.total, 0);
    const iva   = cf.reduce((a, r) => a + ivaOf(r), 0);
    const set = (k, v) => { const el = panel.querySelector(`[data-tile="${k}"]`); if (el) el.textContent = v; };
    set('cf', money(cfSum));   set('cf-sub', `${cf.length} gastos · IVA ${money(iva)}`);
    set('sf', money(sfSum));   set('sf-sub', `${sf.length} gastos`);
    set('tot', money(cfSum + sfSum)); set('tot-sub', `${data.length} líneas en total`);
  }

  /* ---- table interactions ---- */
  rowsEl.addEventListener('click', (e) => {
    const b = e.target.closest('[data-del]');
    if (b) {
      const r = data.find((x) => String(x.id) === b.dataset.del);
      if (r && isLocked(r)) { Lx.toast.error('El comprobante está validado y no se puede eliminar.'); return; }
      data = data.filter((x) => String(x.id) !== b.dataset.del); render(); return;
    }
    const vs = e.target.closest('[data-valshow]');
    if (vs) { showValidacion(vs.dataset.valshow, vs.dataset.valtab); return; }
  });

  panel.querySelector('#btnValidarTodas')?.addEventListener('click', validarTodas);
  rowsEl.addEventListener('change', (e) => {
    const s = e.target.closest('.lx-cat');
    if (s) { const r = data.find((x) => String(x.id) === s.dataset.id); if (r) { r.cat = s.value; r.auto = false; } render(); return; }
    const cen = e.target.closest('.lx-centro');
    if (cen) { const r = data.find((x) => String(x.id) === cen.dataset.id); if (r) r.centro_costos = cen.value; return; }
    const tc = e.target.closest('.lx-tarjeta');
    if (tc) {
      const r = data.find((x) => String(x.id) === tc.dataset.id);
      if (r) {
        const c = cards().find((k) => String(k.id) === tc.value);
        r.tarjeta_id = c ? c.id : null;
        r.tarjeta_nombre = c ? c.nombre : null;
        r.tarjeta_numero = c ? c.numero : null;
      }
    }
  });
  searchEl.addEventListener('input', render);

  /* ---- drop zone ---- */
  xmlInput.addEventListener('change', (e) => { readFiles(e.target.files); xmlInput.value = ''; });
  ['dragenter', 'dragover'].forEach((ev) => dropEl.addEventListener(ev, (e) => {
    e.preventDefault(); dropEl.classList.add('is-over');
  }));
  ['dragleave', 'drop'].forEach((ev) => dropEl.addEventListener(ev, (e) => {
    e.preventDefault();
    if (ev === 'dragleave' && dropEl.contains(e.relatedTarget)) return;
    dropEl.classList.remove('is-over');
  }));
  dropEl.addEventListener('drop', (e) => { if (e.dataTransfer.files.length) readFiles(e.dataTransfer.files); });

  /* ---- modal ---- */
  let mode = 'sf';
  const seg = q('#segTipo');
  const sfFields = q('#sfFields');
  const cfFields = q('#cfFields');
  const mCat = q('#mCat');
  // The add-gasto modal captures "sin factura" rows -> independent flat list.
  mCat.innerHTML = (SIN.length ? SIN : FALLBACK).map((c) => `<option>${esc(c)}</option>`).join('');

  q('#btnAddGasto').addEventListener('click', () => {
    q('#mFecha').value = new Date().toISOString().slice(0, 10);
    Lx.modal.show('modalGasto');
  });
  seg.addEventListener('click', (e) => {
    const b = e.target.closest('button'); if (!b) return;
    mode = b.dataset.m;
    seg.querySelectorAll('button').forEach((x) => x.classList.toggle('is-on', x === b));
    sfFields.hidden = mode !== 'sf';
    cfFields.hidden = mode !== 'cf';
  });

  const btnGuardar = q('#btnGuardarGasto');
  btnGuardar.addEventListener('click', async () => {
    if (mode === 'cf') {
      const xf = q('#mXml').files[0];
      if (!xf) { Lx.toast.error('Selecciona un archivo XML.'); return; }
      await Lx.loading.button(btnGuardar, () => addFromXmlFile(xf, q('#mPdf').files[0] || null));
      Lx.modal.hide('modalGasto');
      q('#mXml').value = ''; q('#mPdf').value = '';
      return;
    }
    const costo = parseFloat(q('#mCosto').value || '0');
    if (!costo) { Lx.toast.error('Captura el costo del gasto.'); return; }
    // Optional annexed receipt (PDF/image) for the sin-factura register.
    const sfFile = q('#mArchivoSf').files[0] || null;
    let pdfB64 = null, pdfName = null;
    if (sfFile) {
      try { pdfB64 = await Lx.loading.button(btnGuardar, () => fileToDataUri(sfFile)); pdfName = sfFile.name; } catch {}
    }
    data.push({
      id: ++ID, tipo: 'sf', fecha: q('#mFecha').value,
      co: q('#mCompania').value || 'Gasto sin factura', rfc: '', uuid: '',
      total: costo, cat: mCat.value, auto: false,
      justificacion: q('#mJustificacion').value || '', xmlName: null, xmlB64: null, pdfName, pdfB64,
    });
    render();
    Lx.modal.hide('modalGasto');
    q('#mCosto').value = ''; q('#mCompania').value = ''; q('#mJustificacion').value = ''; q('#mArchivoSf').value = '';
  });

  /* ---- wizard hook ---- */
  Lx.Wizard.registerStep('gastos', {
    onEnter(state) {
      if (Array.isArray(state.gastos) && state.gastos.length && !data.length) {
        data = state.gastos;
        ID = data.reduce((m, r) => Math.max(m, r.id || 0), 0);
      }
      // If the Tipo de Gasto changed, the con-factura catalog changed too:
      // clear each invoice (con factura) row's category so its select refreshes.
      const t = tipoGasto();
      if (lastTipo !== null && t !== lastTipo) {
        data.forEach((r) => { if (r.tipo === 'cf') { r.cat = ''; r.auto = false; } });
      }
      lastTipo = t;
      render();
    },
    validate() {
      if (!data.length) { Lx.toast.error('Agrega al menos un gasto para continuar.'); return false; }

      // Every con-factura row must be validated and válido before the summary.
      // A Venvers duplicate counts as válido (status 'valido'), so it passes.
      const cf = data.filter((r) => r.tipo === 'cf' && r.xmlB64 && !r.noRegistrable);

      // Both files required: a con-factura row without its PDF can't be validated.
      const sinPdf = cf.filter((r) => !r.pdfB64);
      if (sinPdf.length) {
        Lx.toast.error(`Adjunta el PDF de ${sinPdf.length} factura(s): sin PDF no se pueden validar.`);
        return false;
      }

      const porValidar = cf.filter((r) => !r.val || ['idle', 'error', 'no_validado', 'falta_pdf'].includes(r.val.status));
      const enCurso    = cf.filter((r) => r.val && r.val.status === 'loading');

      if (porValidar.length) {
        // Warn only — don't reprocess. Validation runs when they click "Validar facturas".
        Lx.toast.error('Valida las facturas con "Validar facturas" antes de continuar.');
        return false;
      }
      if (enCurso.length) {
        Lx.toast('Espera a que terminen de validarse las facturas…'); return false;
      }
      const invalidas = cf.filter((r) => r.val.status !== 'valido');
      if (invalidas.length) {
        Lx.toast.error(`Hay ${invalidas.length} factura(s) inválida(s). Corrígelas o elimínalas para continuar.`);
        return false;
      }

      if (cards().length > 1 && data.some((r) => !r.tarjeta_id)) {
        Lx.toast.error('Selecciona la tarjeta para cada gasto.'); return false;
      }
      return true;
    },
    collect(state) { state.gastos = data; },
  });

  render();
}