<style>
    body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; background: #f7f8fa; margin: 0; }
    .page-header { background: #1a1a2e; padding: 20px 32px; display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
    .page-header h1 { color: #fff; font-size: 18px; font-weight: 700; margin: 0; }
    .page-header .sub { color: rgba(255, 255, 255, .7); font-size: 13px; margin-top: 2px; }
    .page-header a.back { color: rgba(255, 255, 255, .85); font-size: 13px; text-decoration: none; }
    .page-header a.back:hover, .page-header a.back:focus-visible { color: #fff; text-decoration: underline; }
    .page-body { padding: 28px 32px; max-width: 1040px; margin: 0 auto; }
    @media (max-width: 640px) { .page-body, .page-header { padding-left: 16px; padding-right: 16px; } }
    .section-box { border: 1.5px solid #e5e7eb; border-radius: 12px; padding: 22px 24px 24px; margin-top: 24px; background: #fff; position: relative; }
    .section-legend { position: absolute; top: -11px; left: 16px; background: #fff; padding: 0 8px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: #4b5563; }
    .section-note { font-size: 13px; color: #4b5563; margin: 0 0 16px; line-height: 1.5; }
    .field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 20px; }
    .field-grid .full { grid-column: 1 / -1; }
    @media (max-width: 640px) { .field-grid { grid-template-columns: 1fr; } }
    .fld label, .fld .lbl { display: block; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: #374151; margin: 0 0 6px; }
    .fld input[type=text], .fld input[type=email], .fld textarea, .fld select { width: 100%; padding: 10px 12px; border: 1px solid #9ca3af; border-radius: 8px; font: inherit; font-size: 14px; box-sizing: border-box; background: #fff; color: #111827; }
    .fld textarea { min-height: 70px; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12.5px; }
    .fld input:focus, .fld textarea:focus, .fld select:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, .25); }
    .fld .hint { color: #4b5563; font-size: 12px; margin-top: 4px; }
    .fld .error { color: #b91c1c; font-size: 12px; margin-top: 4px; }
    .checks { display: flex; flex-direction: column; gap: 6px; }
    .checks label { display: flex; gap: 8px; align-items: flex-start; font-size: 14px; color: #111827; text-transform: none; letter-spacing: 0; font-weight: 400; margin: 0; }
    .checks code { font-size: 12.5px; }
    .client-pick { max-height: 240px; overflow: auto; border: 1px solid #d1d5db; border-radius: 8px; padding: 8px 10px; }
    .btn-primary { display: inline-flex; align-items: center; gap: 7px; background: #2563eb; color: #fff; border: none; border-radius: 9px; padding: 10px 20px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
    .btn-primary:hover { background: #1d4ed8; }
    .btn { padding: 8px 14px; border-radius: 7px; font: inherit; font-size: 12.5px; font-weight: 600; cursor: pointer; border: 1.5px solid #9ca3af; background: #fff; color: #1f2937; text-decoration: none; display: inline-block; }
    .btn:hover { border-color: #2563eb; color: #1d4ed8; background: #eff6ff; }
    .btn-danger { border-color: #dc2626; color: #b91c1c; }
    .btn-danger:hover { background: #fef2f2; color: #991b1b; border-color: #b91c1c; }
    .btn:focus-visible, .btn-primary:focus-visible, a:focus-visible { outline: 3px solid #2563eb; outline-offset: 2px; }
    .alert { border-radius: 10px; padding: 12px 16px; font-size: 14px; margin: 16px 0 0; line-height: 1.5; }
    .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
    .alert-warn { background: #fffbeb; border: 1px solid #fde68a; color: #78350f; }
    table.grid { width: 100%; border-collapse: collapse; font-size: 13.5px; }
    table.grid th, table.grid td { text-align: left; padding: 8px 10px; border-top: 1px solid #e5e7eb; vertical-align: top; }
    table.grid th { border-top: 0; font-size: 11.5px; text-transform: uppercase; letter-spacing: .05em; color: #4b5563; }
    .table-wrap { overflow-x: auto; }
    .pill { display: inline-block; font-size: 11.5px; font-weight: 700; border-radius: 999px; padding: 2px 9px; }
    .pill.active { background: #dcfce7; color: #14532d; }
    .pill.suspended { background: #fef3c7; color: #78350f; }
    .pill.revoked { background: #fee2e2; color: #7f1d1d; }
    .mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12.5px; word-break: break-all; }
    pre.pem { background: #0f172a; color: #e5e7eb; border-radius: 8px; padding: 10px 12px; font-size: 12px; overflow-x: auto; white-space: pre-wrap; word-break: break-all; margin: 6px 0; }
    .row-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .row-actions form { margin: 0; }
    .muted { color: #4b5563; }
</style>
