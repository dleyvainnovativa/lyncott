{{-- STEP 3 · Gestión de gastos (Phase 4) --}}
<style>
    /* Card column: wide enough to show the full card label (name + number). */
    .lx-cardsel {
        min-width: 260px;
        max-width: 360px;
        font-size: .82rem;
    }

    .lx-cardlbl {
        font-family: 'JetBrains Mono', monospace;
        font-size: .78rem;
        white-space: nowrap;
    }

    th.js-card-col {
        min-width: 260px;
    }

    .lx-table td[data-label="Tarjeta"] {
        white-space: nowrap;
    }

    /* Fiscal validation (Venvers) */
    .lx-val {
        font-size: .76rem;
    }

    .lx-val-btn {
        border: 1px solid var(--lx-line);
        background: var(--lx-surface);
        color: var(--lx-fg);
        padding: 3px 11px;
        border-radius: 8px;
        cursor: pointer;
        font-weight: 600;
    }

    .lx-val-btn:hover {
        border-color: var(--lx-red);
        color: var(--lx-red);
    }

    .lx-valchip {
        border: 0;
        padding: 3px 10px;
        border-radius: 20px;
        font-weight: 700;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .lx-val-ok {
        background: rgba(31, 138, 83, .12);
        color: #1f8a53;
    }

    .lx-val-bad {
        background: rgba(212, 37, 49, .12);
        color: #c02630;
    }

    .lx-val-warn {
        background: rgba(214, 158, 46, .16);
        color: #936711;
    }

    .lx-val-na {
        color: var(--lx-faint);
    }

    .lx-val-loading {
        color: var(--lx-muted);
    }

    /* Short Venvers message under the validation chip. */
    .lx-valmsg {
        font-size: .68rem;
        color: var(--lx-muted);
        margin-top: 3px;
        max-width: 190px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        font-style: italic;
    }

    .msg_danger {
        color: #c02630;
    }

    /* PDF pill when the file is missing: danger (not muted) so it stands out. */
    .lx-pill--danger {
        background: rgba(212, 37, 49, .12);
        color: #c02630;
    }

    /* Per-row Centro de costos select in the invoice list. */
    .lx-centrosel {
        min-width: 150px;
        max-width: 230px;
        font-size: .82rem;
    }

    .lx-table td[data-label="Centro de costos"] {
        white-space: nowrap;
    }

    .lx-valrow {
        display: flex;
        align-items: flex-start;
        gap: 9px;
        padding: 8px 2px;
        border-bottom: 1px solid var(--lx-line);
    }

    .lx-valrow .ic-ok {
        color: #1f8a53;
    }

    .lx-valrow .ic-fail {
        color: #c02630;
    }

    .lx-valrow .ic-na {
        color: var(--lx-faint);
    }

    .lx-valrow i {
        margin-top: 2px;
    }

    .lx-valrow .vn {
        font-weight: 600;
        font-size: .86rem;
    }

    .lx-valrow .vd {
        font-size: .78rem;
        color: var(--lx-muted);
    }

    /* "PDF no verificado" badge (filename fallback — folio not cross-checked). */
    .lx-pill--unver {
        background: rgba(214, 158, 46, .16);
        color: #936711;
    }

    /* Validation modal tabs (Venvers / Productos). */
    .lx-mtabs {
        display: flex;
        gap: 4px;
        border-bottom: 1px solid var(--lx-line);
        margin-bottom: 14px;
    }

    .lx-mtab {
        border: 0;
        background: transparent;
        color: var(--lx-muted);
        font-weight: 600;
        font-size: .86rem;
        padding: 8px 14px;
        border-bottom: 2px solid transparent;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .lx-mtab.is-on {
        color: var(--lx-red);
        border-bottom-color: var(--lx-red);
    }

    .lx-mtab .lx-mtab-badge {
        background: var(--lx-surface-2, rgba(0, 0, 0, .06));
        color: var(--lx-muted);
        border-radius: 20px;
        font-size: .72rem;
        padding: 1px 7px;
        font-weight: 700;
    }

    /* Products summary table (second tab). */
    .lx-prod {
        width: 100%;
        border-collapse: collapse;
        font-size: .82rem;
    }

    .lx-prod th {
        text-align: left;
        font-size: .74rem;
        text-transform: uppercase;
        letter-spacing: .3px;
        color: var(--lx-muted);
        border-bottom: 1px solid var(--lx-line);
        padding: 6px 8px;
    }

    .lx-prod td {
        padding: 7px 8px;
        border-bottom: 1px solid var(--lx-line);
        vertical-align: top;
    }

    .lx-prod .lx-prod-code {
        font-family: 'JetBrains Mono', monospace;
        font-weight: 600;
        white-space: nowrap;
    }

    .lx-prod .lx-prod-dgcc {
        font-family: 'JetBrains Mono', monospace;
        color: var(--lx-muted);
        font-size: .76rem;
        white-space: nowrap;
    }

    .lx-prod .lx-prod-desc {
        color: var(--lx-muted);
    }

    .lx-prod-empty {
        color: var(--lx-faint);
        font-style: italic;
        padding: 14px 4px;
    }

    .lx-regla-nota {
        font-size: .82rem;
        color: var(--lx-muted);
        margin-bottom: 10px;
    }

    /* Pills rendered as buttons (clickable advertencia pill) match the span pills. */
    button.lx-pill {
        border: 0;
        cursor: pointer;
        font: inherit;
        line-height: inherit;
    }
</style>
<div class="lx-panel-head">
    <span class="lx-ico"><i class="fa-solid fa-file-invoice-dollar"></i></span>
    <div>
        <h2>Gestión de gastos</h2>
        <p>Arrastra los XML (y PDF) de tus facturas o captura gastos sin comprobante.
            El sistema lee el CFDI, empareja el PDF con su XML por folio fiscal (UUID) y clasifica cada línea.</p>
    </div>
</div>

{{-- Summary tiles --}}
<div class="lx-tiles">
    <div class="lx-tile">
        <div class="lx-k"><span class="lx-tag" style="background:var(--lx-ok)"></span>Con factura</div>
        <div class="lx-v lx-tnum" data-tile="cf">$0.00</div>
        <div class="lx-sub" data-tile="cf-sub">0 gastos · IVA $0.00</div>
    </div>
    <div class="lx-tile">
        <div class="lx-k"><span class="lx-tag" style="background:var(--lx-neutral)"></span>Sin factura</div>
        <div class="lx-v lx-tnum" data-tile="sf">$0.00</div>
        <div class="lx-sub" data-tile="sf-sub">0 gastos</div>
    </div>
    <div class="lx-tile is-total">
        <div class="lx-k">Total comprobación</div>
        <div class="lx-v lx-tnum" data-tile="tot">$0.00</div>
        <div class="lx-sub" data-tile="tot-sub">0 líneas en total</div>
    </div>
</div>

{{-- Intake: drop zone + add buttons --}}
<div class="row g-3 align-items-stretch mb-3">
    <div class="col-lg-8">
        <label class="lx-drop h-100 mb-0" id="lxDrop">
            <span class="lx-drop__big"><i class="fa-solid fa-cloud-arrow-down"></i></span>
            <span>
                <span class="lx-drop__t">Arrastra tus archivos XML y PDF aquí</span>
                <span class="lx-drop__d">o <b>haz clic para seleccionar</b> · CFDI 4.0 · el PDF se empareja con el XML por folio fiscal (UUID)</span>
            </span>
            <input type="file" id="lxXmlInput" accept=".xml,text/xml,.pdf,application/pdf" multiple hidden>
        </label>
    </div>
    <div class="col-lg-4 d-flex flex-column gap-2 justify-content-center">
        <button type="button" class="btn btn-lx" id="btnAddGasto">
            <i class="fa-solid fa-plus me-1"></i> Agregar gasto
        </button>
    </div>
</div>

{{-- Toolbar --}}
<div class="d-flex align-items-center gap-2 flex-wrap mb-3">
    <div class="input-group" style="max-width:300px">
        <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
        <input type="text" class="form-control" id="lxSearch" placeholder="Buscar por emisor, RFC o categoría…">
    </div>
    <button type="button" class="btn btn-lx-ok ms-auto" id="btnValidarTodas">
        <i class="fa-solid fa-shield-halved me-1"></i> Validar facturas
    </button>
    <span class="ms-auto d-none" style="font-size:.82rem;color:var(--lx-muted)" data-tile="count">0 gastos</span>
</div>

{{-- Table --}}
<div class="lx-card">
    <div class="lx-tbl-scroll">
        <table class="lx-table">
            <thead>
                <tr>
                    <th>Tipo</th>
                    <th>Fecha</th>
                    <th>Emisor</th>
                    <th>Categoría</th>
                    <th>Centro de costos</th>
                    <th class="js-card-col" hidden>Tarjeta</th>
                    <th style="text-align:right">Importe</th>
                    <th style="text-align:right">IVA</th>
                    <th style="text-align:right">ISR Ret.</th>
                    <th style="text-align:right">Validación</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="lxRows"></tbody>
        </table>
    </div>
</div>

<div class="lx-note">
    <i class="fa-solid fa-lightbulb"></i>
    <span><b>Categoría automática:</b> al leer el XML se sugiere la categoría según el emisor
        (aerolíneas → Transportación Aérea, hoteles → Hotel). El campo queda editable en cada línea.</span>
</div>

<div class="lx-foot">
    <button type="button" class="btn btn-lx-ghost" data-wizard-prev>
        <i class="fa-solid fa-arrow-left me-1"></i> Anterior
    </button>
    <button type="button" class="btn btn-lx" data-wizard-next>
        Siguiente <i class="fa-solid fa-arrow-right ms-1"></i>
    </button>
</div>

{{-- Add-gasto modal --}}
<div class="modal fade" id="modalGasto" tabindex="-1" aria-labelledby="modalGastoTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header lx-modal-head">
                <h3 class="modal-title h5 mb-0" id="modalGastoTitle">Agregar gasto</h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="lx-seg mb-3 d-none" id="segTipo" role="tablist">
                    <button type="button" class="is-on" data-m="sf">Sin factura</button>
                    <button type="button" data-m="cf">Con factura (XML)</button>
                </div>

                {{-- Sin factura (manual) --}}
                <div id="sfFields" class="d-flex flex-column gap-3">
                    <div>
                        <label class="form-label" for="mCat">Categoría</label>
                        <select class="form-select" id="mCat"></select>
                    </div>
                    <div>
                        <label class="form-label" for="mFecha">Fecha</label>
                        <input type="date" class="form-control lx-mono" id="mFecha">
                    </div>
                    <div>
                        <label class="form-label" for="mCosto">Costo (MXN)</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" class="form-control lx-mono" id="mCosto" placeholder="0.00" step="0.01" min="0">
                        </div>
                    </div>
                    <div>
                        <label class="form-label" for="mCompania">Compañía / concepto</label>
                        <input type="text" class="form-control" id="mCompania" placeholder="Ej. Taxi aeropuerto">
                    </div>
                    <div>
                        <label class="form-label" for="mJustificacion">Justificación</label>
                        <textarea class="form-control" id="mJustificacion" rows="2" placeholder="Motivo del gasto"></textarea>
                    </div>
                    <div>
                        <label class="form-label" for="mArchivoSf">Comprobante (PDF/imagen) <span style="font-weight:400;color:var(--lx-faint)">(opcional)</span></label>
                        <input type="file" class="form-control" id="mArchivoSf" accept=".pdf,application/pdf,image/*">
                    </div>
                </div>

                {{-- Con factura (XML + optional PDF) --}}
                <div id="cfFields" class="d-flex flex-column gap-3 d-none" hidden>
                    <div>
                        <label class="form-label" for="mXml">Archivo XML (CFDI 4.0) *</label>
                        <input type="file" class="form-control" id="mXml" accept=".xml,text/xml">
                    </div>
                    <div>
                        <label class="form-label" for="mPdf">Archivo PDF/imagen <span style="font-weight:400;color:var(--lx-faint)">(opcional)</span></label>
                        <input type="file" class="form-control" id="mPdf" accept=".pdf,application/pdf,image/*">
                    </div>
                    <p style="font-size:.78rem;color:var(--lx-faint);margin:0">
                        El importe, fecha, emisor y UUID se extraen del XML automáticamente;
                        la categoría se sugiere y queda editable en la tabla.
                    </p>
                </div>
            </div>
            <div class="modal-footer lx-modal-foot">
                <button type="button" class="btn btn-lx-ghost" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-lx" id="btnGuardarGasto">Guardar</button>
            </div>
        </div>
    </div>
</div>

{{-- Validation detail modal --}}
<div class="modal fade" id="modalValidacion" tabindex="-1" aria-labelledby="modalValidacionTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header lx-modal-head">
                <h3 class="modal-title h5 mb-0" id="modalValidacionTitle">Validación fiscal (SAT)</h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="lx-mtabs" role="tablist">
                    <button type="button" class="lx-mtab is-on" data-mtab="validacion" role="tab">
                        <i class="fa-solid fa-shield-halved"></i> Validación fiscal
                    </button>
                    <button type="button" class="lx-mtab" data-mtab="reglas" role="tab">
                        <i class="fa-solid fa-triangle-exclamation"></i> Reglas
                        <span class="lx-mtab-badge" id="valReglasCount" hidden>0</span>
                    </button>
                    <button type="button" class="lx-mtab" data-mtab="productos" role="tab">
                        <i class="fa-solid fa-boxes-stacked"></i> Productos
                        <span class="lx-mtab-badge" id="valProdCount" hidden>0</span>
                    </button>
                </div>

                {{-- Tab 1 · Venvers fiscal validation --}}
                <div data-mpane="validacion">
                    <div id="valHead" class="mb-3"></div>
                    <div id="valBody"></div>
                </div>

                {{-- Tab 2 · Reglas / advertencias (no bloquean) --}}
                <div data-mpane="reglas" hidden>
                    <div id="valReglas"></div>
                </div>

                {{-- Tab 3 · Products summary (ClaveProdServ classification) --}}
                <div data-mpane="productos" hidden>
                    <div id="valProductos"></div>
                </div>
            </div>
            <div class="modal-footer lx-modal-foot">
                <button type="button" class="btn btn-lx" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>