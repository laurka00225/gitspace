<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><style>
body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#1e293b}
h1{font-size:18px;color:#2E7D32;margin:0 0 4px}
h2{font-size:13px;margin:18px 0 6px;border-bottom:1px solid #cbd5e1;padding-bottom:3px;color:#0f172a}
table{width:100%;border-collapse:collapse}td{padding:4px 6px;border:1px solid #e2e8f0;vertical-align:top}
td.k{width:30%;background:#f1f5f9;font-weight:bold}.pre{white-space:pre-wrap}
.muted{color:#64748b}
</style></head><body>
<h1>Rapport d'incident</h1>
<div class="muted">SysHelpdesk — Service Système — généré le {{ now()->format('d/m/Y H:i') }}</div>
<h2>Identification</h2>
<table>
<tr><td class="k">Ticket</td><td>{{ $r->ticket?->number }} — {{ $r->ticket?->title }}</td></tr>
<tr><td class="k">Priorité</td><td>{{ $r->ticket?->priority }}</td></tr>
<tr><td class="k">Catégorie / service</td><td>{{ $r->ticket?->category?->name }} {{ $r->ticket?->itService ? '/ '.$r->ticket->itService->name : '' }}</td></tr>
<tr><td class="k">Problème lié</td><td>{{ $r->problem?->number }} {{ $r->problem?->title }}</td></tr>
<tr><td class="k">Rédacteur</td><td>{{ $r->author?->name }}</td></tr>
<tr><td class="k">Échéance</td><td>{{ $r->due_at?->format('d/m/Y H:i') }}</td></tr>
<tr><td class="k">Validation</td><td>{{ $r->status === 'valide' ? 'Validé par '.$r->validator?->name.' le '.$r->validated_at?->format('d/m/Y H:i') : 'Non validé' }}</td></tr>
</table>
<h2>Chronologie</h2><div class="pre">{{ $r->chronology }}</div>
<h2>Impact</h2><div class="pre">{{ $r->impact }}</div>
<h2>Cause</h2><div class="pre">{{ $r->cause }}</div>
<h2>Actions menées et correctives</h2><div class="pre">{{ $r->actions }}</div>
<h2>Enseignements</h2><div class="pre">{{ $r->lessons }}</div>
</body></html>
