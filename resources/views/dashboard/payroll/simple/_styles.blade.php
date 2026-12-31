{{-- Simple payroll screens: few words, one main action per screen. --}}
<style>
.zs { --forest:#0A3B22; --green:#00742D; --g50:#E5F3EC; --mist:#F3F6F2; --line:#DCE5DE; --ink:#15201A; --ink2:#45524A; --mute:#5E6B63; --amber:#8A4A12; --amberbg:#FFF6EC; --amberline:#F1D3B3;
      color: var(--ink); font-variant-numeric: tabular-nums; max-width: 1200px; }
.zs-top { display:flex; flex-wrap:wrap; align-items:center; gap:12px; margin-bottom:18px; }
.zs-steps { list-style:none; margin:0; padding:0; display:flex; flex-wrap:wrap; gap:10px; font-size:.9rem; font-weight:700; }
.zs-steps li { display:flex; align-items:center; gap:8px; color:var(--mute); }
.zs-steps li .dot { width:26px; height:26px; border-radius:50%; border:2px solid #C9D3CC; display:flex; align-items:center; justify-content:center; font-size:.8rem; }
.zs-steps li.on { color:var(--forest); } .zs-steps li.on .dot { background:var(--forest); border-color:var(--forest); color:#fff; }
.zs-steps li.done { color:#0F5C38; } .zs-steps li.done .dot { background:var(--green); border-color:var(--green); color:#fff; }
.zs-steps .bar { width:36px; height:2px; background:#C9D3CC; align-self:center; }
.zs-top .zs-mode { margin-left:auto; }
.zs h1 { font-size:2rem; letter-spacing:-.02em; color:var(--forest); margin:0; font-weight:800; }
.zs .sub { margin:.4rem 0 0; color:var(--ink2); }
.zs-card { background:#fff; border:1px solid var(--line); border-radius:20px; padding:24px; }
.zs-hero { text-align:center; padding:44px 24px; }
.zs-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:14px; }
.zs-kpi { background:var(--mist); border-radius:14px; padding:16px 18px; text-align:left; }
.zs-card .zs-kpi { background:var(--mist); }
.zs-kpi-out { background:#fff; border:1px solid var(--line); }
.zs-kpi small { display:block; font-size:.8rem; color:var(--mute); }
.zs-kpi b { display:block; margin-top:4px; font-size:1.4rem; font-weight:800; }
.zs-kpi .hint { display:block; margin-top:2px; font-size:.75rem; color:var(--mute); }
.zs-btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; border-radius:14px; padding:14px 26px; min-height:52px; font-weight:800; font-size:1.05rem; text-decoration:none; border:1px solid transparent; cursor:pointer; }
.zs-btn-go { background:var(--green); color:#fff; } .zs-btn-go:hover { background:#00632a; color:#fff; }
.zs-btn-line { background:#fff; color:var(--forest); border-color:var(--forest); } .zs-btn-line:hover { background:var(--g50); color:var(--forest); }
.zs-btn-sm { padding:9px 14px; min-height:42px; font-size:.9rem; border-radius:10px; }
.zs-attn { background:var(--amberbg); border:1px solid var(--amberline); border-radius:16px; padding:4px 18px; }
.zs-attn-row { display:flex; flex-wrap:wrap; align-items:center; gap:12px; padding:12px 0; }
.zs-attn-row + .zs-attn-row { border-top:1px solid var(--amberline); }
.zs-attn-row .ic { color:var(--amber); }
.zs-attn-row .tx { flex:1; min-width:220px; }
.zs-table-wrap { background:#fff; border:1px solid var(--line); border-radius:16px; overflow-x:auto; }
.zs-table { width:100%; border-collapse:collapse; font-size:.9rem; }
.zs-table th { padding:11px 12px; font-size:.75rem; font-weight:600; color:var(--mute); text-align:right; white-space:nowrap; }
.zs-table th:first-child, .zs-table td:first-child { text-align:left; padding-left:16px; }
.zs-table td { padding:11px 12px; text-align:right; white-space:nowrap; border-top:1px solid #E6ECE7; }
.zs-table td.net, .zs-table th.net { background:#F2F8F4; font-weight:800; }
.zs-table th.net { color:#0F5C38; }
.zs-table tfoot td { border-top:2px solid var(--ink); font-weight:800; }
.zs-table .who b { display:block; } .zs-table .who small { color:var(--mute); }
.zs-ok { color:#0F5C38; font-weight:700; } .zs-check { color:var(--amber); font-weight:700; }
.zs-done { background:var(--forest); color:#fff; border-radius:20px; padding:30px 32px; display:flex; flex-wrap:wrap; align-items:center; gap:20px; }
.zs-done .big { width:60px; height:60px; border-radius:50%; background:var(--green); display:flex; align-items:center; justify-content:center; font-size:1.8rem; }
.zs-done h1 { color:#fff; font-size:1.8rem; } .zs-done p { margin:.3rem 0 0; color:#CFE6D7; }
.zs-actions { display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:16px; }
.zs-action { background:#fff; border:1px solid var(--line); border-radius:18px; padding:22px; display:flex; flex-direction:column; gap:8px; }
.zs-action .ico { width:44px; height:44px; border-radius:12px; background:var(--g50); color:#0F5C38; display:flex; align-items:center; justify-content:center; font-size:1.3rem; }
.zs-action h2 { font-size:1.1rem; font-weight:800; margin:0; } .zs-action p { margin:0; color:var(--ink2); font-size:.92rem; }
.zs-action form, .zs-action .zs-btn { margin-top:auto; }
.zs-foot { display:flex; flex-wrap:wrap; align-items:center; justify-content:flex-end; gap:14px; }
.zs-note { font-size:.85rem; color:var(--mute); }
.zs-chips { display:flex; flex-wrap:wrap; gap:10px; }
.zs-chip { background:#fff; border:1px solid var(--line); border-radius:999px; padding:8px 14px; text-decoration:none; color:var(--ink); font-size:.9rem; }
.zs-chip[aria-pressed="true"] { background:var(--forest); border-color:var(--forest); color:#fff; }
.zs-warn { background:var(--amberbg); border:1px solid var(--amberline); color:#5C3A10; border-radius:14px; padding:12px 16px; }
.zs-bad { background:#FDECEC; border:1px solid #F3C4C4; color:#7A1E1E; border-radius:14px; padding:12px 16px; }
.zs-bar { display:flex; height:36px; border-radius:10px; overflow:hidden; font-size:.75rem; font-weight:700; color:#fff; }
.zs-bar span { display:flex; align-items:center; justify-content:center; overflow:hidden; white-space:nowrap; }
@media (max-width: 640px) { .zs h1 { font-size:1.6rem; } .zs-mode { margin-left:0; } }
</style>
