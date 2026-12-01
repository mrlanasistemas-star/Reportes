<style>
    @include('reports.partials.montserrat-font-face')
    @page { size: letter landscape; margin: 0; }
    :root {
        --lime: #9BDD4F;
        --lime-edge: #86C93F;
        --lime-soft: #EAF6DC;
        --lime-row: #EDF7E3;
        --green-dark: #2F6A2F;
        --green-text: #3D7A1F;
        --cyan: #80D8E8;
        --cyan-soft: #E2F5F9;
        --teal: #1E6672;
        --red: #B03A3A;
        --red-soft: #FADDE0;
        --amber: #A2660E;
        --amber-soft: #FCE9C8;
        --grey: #4A5056;
        --grey-soft: #E8EAEC;
        --ink: #111518;
        --muted: #5D646B;
        --line: #E3E6E8;
        --page: #F2F4F3;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { background: var(--page); }
    body {
        font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif;
        color: var(--ink);
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .sheet {
        position: relative;
        width: {{ $width }}px;
        height: {{ $height }}px;
        margin: 0 auto;
        overflow: hidden;
        background: var(--page);
    }
    /* Header */
    .sh-header {
        height: 141px;
        background: #fff;
        display: flex;
        align-items: flex-start;
        padding: 20px 48px 0;
    }
    .sh-logo { width: 282px; height: 98px; display: flex; align-items: center; }
    .sh-logo img { max-width: 250px; max-height: 96px; display: block; }
    .sh-titles { flex: 1; padding-top: 18px; }
    .sh-titles h1 { font-size: 40px; font-weight: 800; letter-spacing: 0.5px; line-height: 1; }
    .sh-subtitle { margin-top: 12px; font-size: 18px; font-weight: 700; letter-spacing: 0.6px; }
    .sh-subtitle .dot { margin: 0 8px; }
    .sh-tagline { margin-top: 9px; font-size: 14.5px; color: var(--muted); letter-spacing: 0.5px; }
    .sh-period { width: 380px; text-align: right; padding-top: 8px; }
    .sh-badge {
        display: inline-block; width: 246px; text-align: center;
        background: var(--cyan); border-radius: 18px; padding: 8px 0;
        font-size: 16px; font-weight: 700; letter-spacing: 0.6px; color: #0F2F38;
    }
    .sh-heading { margin-top: 20px; font-size: 16px; font-weight: 700; letter-spacing: 0.5px; }
    .sh-types { margin-top: 9px; font-size: 13.5px; color: var(--muted); letter-spacing: 0.4px; }
    .sh-types .on { color: var(--ink); font-weight: 700; background: var(--lime-soft); border-radius: 4px; padding: 1px 5px; }
    .sh-rule { height: 6px; margin: 0 48px; background: linear-gradient(90deg, var(--lime), var(--cyan)); border-radius: 3px; }
    .sh-body { padding: 23px 48px 0; display: grid; grid-template-rows: 128px 326px 307px 172px; gap: 21px; }
    .sh-footer {
        position: absolute; left: 48px; right: 48px; bottom: 26px;
        display: flex; justify-content: space-between;
        font-size: 13.5px; color: var(--muted);
    }
    .sh-footer b { color: var(--ink); font-family: Consolas, 'DejaVu Sans Mono', monospace; }

    /* Cards */
    .card {
        background: #fff; border-radius: 16px;
        box-shadow: 0 2px 6px rgba(20, 30, 25, 0.10), 0 1px 2px rgba(20, 30, 25, 0.06);
        padding: 16px 22px 14px; overflow: hidden; position: relative;
    }
    .card-title { display: flex; align-items: center; gap: 12px; font-size: 18.5px; font-weight: 700; letter-spacing: 0.4px; height: 34px; }
    .card-title .chip { width: 34px; height: 34px; }
    .chip {
        display: inline-flex; align-items: center; justify-content: center;
        width: 32px; height: 32px; border-radius: 9px; flex: none;
    }
    .chip svg { width: 22px; height: 22px; }
    .chip.green { background: var(--lime-soft); color: var(--green-dark); }
    .chip.red { background: var(--red-soft); color: var(--red); }
    .chip.grey { background: var(--grey-soft); color: var(--grey); }
    .chip.cyan { background: var(--cyan-soft); color: var(--teal); }
    .chip.amber { background: var(--amber-soft); color: var(--amber); }
    .muted { color: var(--muted); }
    .na { font-size: 15px !important; color: var(--muted) !important; font-weight: 600 !important; }

    /* KPI row */
    .kpis { display: grid; grid-template-columns: repeat(7, 1fr); gap: 14px; }
    .kpi { border-left: 7px solid var(--lime); padding: 14px 8px 12px 12px; border-radius: 12px; }
    .kpi.tone-red { border-left-color: var(--red); }
    .kpi.tone-grey { border-left-color: var(--grey); }
    .kpi.tone-cyan { border-left-color: var(--cyan); }
    .kpi.tone-amber { border-left-color: var(--amber); }
    .kpi-label { display: flex; align-items: center; gap: 9px; font-size: 14px; font-weight: 700; color: #33393E; letter-spacing: 0.3px; white-space: nowrap; }
    .kpi-value { margin-top: 6px; font-weight: 800; line-height: 46px; height: 46px; white-space: nowrap; letter-spacing: 0.3px; }
    .kpi-value.red { color: var(--red); }
    .kpi-value.amber { color: var(--amber); }
    .kpi-sub { margin-top: 6px; font-size: 13px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    /* Ring */
    .ring-card { text-align: center; }
    .ring-wrap { position: relative; width: 186px; height: 186px; margin: 4px auto 0; }
    .ring-wrap svg { position: absolute; inset: 0; }
    .ring-center { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .ring-big { font-size: 48px; font-weight: 800; line-height: 1; }
    .ring-of { margin-top: 6px; font-size: 13.5px; color: #3D4349; }
    .ring-pct { margin-top: 3px; font-size: 41px; font-weight: 800; letter-spacing: 0.5px; line-height: 1; }
    .pill {
        display: inline-block; border-radius: 16px; padding: 6px 24px;
        font-size: 14.5px; font-weight: 700; letter-spacing: 0.6px;
    }
    .pill.amber { background: var(--amber-soft); color: var(--amber); }
    .pill.green { background: var(--lime-soft); color: var(--green-text); }
    .pill.grey { background: var(--grey-soft); color: var(--muted); }

    /* Label / value lists */
    .kv { display: flex; justify-content: space-between; align-items: baseline; }
    .kv .k { font-size: 15px; color: #3D4349; }
    .kv .v { font-size: 19px; font-weight: 700; }
    .v.red { color: var(--red); }
    .v.teal { color: var(--teal); }
    .v.amber { color: var(--amber); }
    .v.green { color: var(--green-text); }
    .divider { height: 1px; background: var(--line); }

    /* Tables */
    table.grid { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 14.5px; }
    table.grid th { background: var(--lime); text-align: left; font-weight: 700; padding: 6px 10px; }
    table.grid th:first-child { border-radius: 6px 0 0 6px; }
    table.grid th:last-child { border-radius: 0 6px 6px 0; }
    table.grid td { padding: 0 10px; color: #23292E; }
    table.grid tbody tr:nth-child(even) td { background: #F6F7F7; }
    table.grid tr.total td { background: var(--lime-row) !important; font-weight: 700; color: var(--ink); }
    td.good { color: var(--green-text) !important; font-weight: 700; }
    td.bad { color: var(--red) !important; font-weight: 700; }

    /* Findings row */
    .row4 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 17px; }
    .free-text { margin-top: 6px; font-size: 15.5px; line-height: 1.45; color: #23292E; overflow: hidden; }
    .free-text p + p { margin-top: 4px; }
    .clamp-3 { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
    .clamp-2 { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .ruled { margin-top: 10px; height: 64px; background: repeating-linear-gradient(transparent 0 29px, #D5DADD 29px 30px); }
    .commit { position: absolute; left: 24px; right: 24px; bottom: 18px; }
    .commit .label { font-size: 13.5px; font-weight: 700; color: #3D4349; }
    .commit .line { margin-top: 4px; border-bottom: 1.5px solid #8A9096; min-height: 20px; font-size: 14px; padding-bottom: 2px; }
    /* Two signatures side by side: blank writing space above a ruled line, the role (and name) centered under it. */
    .signs { position: absolute; left: 22px; right: 22px; bottom: 12px; display: grid; grid-template-columns: 1fr 1fr; gap: 24px; align-items: end; }
    .sign { text-align: center; min-width: 0; }
    .sign .space { height: 70px; }
    .sign .line { border-top: 1.5px solid #6D747A; }
    .sign .role { padding-top: 5px; font-size: 12.5px; font-weight: 700; color: #3D4349; letter-spacing: 0.2px; line-height: 1.25; }
    .sign .name { margin-top: 1px; font-size: 12px; color: #6D747A; line-height: 1.25; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    /* Pareto */
    .pareto-legend { display: flex; gap: 22px; align-items: center; color: #3D4349; margin: 4px 0 2px 14px; }
    .pareto-legend span { display: inline-flex; align-items: center; gap: 6px; }
    .pareto-legend i { display: inline-block; width: 14px; height: 12px; border-radius: 2px; }
    .pareto-svg { display: block; overflow: visible; }
    .pareto-svg text { font-family: inherit; }
    .pareto-empty { margin: 40px 20px; font-size: 16px; color: var(--muted); text-align: center; }
    .pareto-boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 4px; }
    .pbox { border-radius: 8px; text-align: center; font-weight: 700; letter-spacing: 0.3px; padding: 5px 8px; line-height: 1.3; }
    .pbox .b { color: var(--ink); }
    .pbox.group { background: var(--lime-soft); color: var(--green-text); }
    .pbox.rest { background: var(--cyan-soft); color: var(--teal); }

    /* Goal bars */
    .goal-legend { display: flex; gap: 70px; margin: 0 0 0 26px; font-size: 14.5px; font-weight: 700; }
    .goal-legend span { display: inline-flex; align-items: center; gap: 6px; }
    .goal-legend i { width: 12px; height: 12px; border-radius: 50%; display: inline-block; }
</style>
