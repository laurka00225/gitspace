<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><style>
body{font-family:DejaVu Sans,sans-serif;font-size:10.5px;color:#1e293b}
h1{font-size:18px;color:#1d4ed8;margin:0}h2{font-size:13px;margin:16px 0 6px;color:#0f172a}
table{width:100%;border-collapse:collapse}th,td{padding:5px 6px;border:1px solid #e2e8f0;text-align:left}
th{background:#1e3a8a;color:#fff}.ok{color:#15803d;font-weight:bold}.ko{color:#b91c1c;font-weight:bold}.muted{color:#64748b}
</style></head><body>
@php
    $g = $d['global']; $t = $d['targets']; $c = $d['compliance'];
    $f = fn ($v, $s = '') => $v === null ? '—' : $v.$s;
    $st = fn ($v) => $v === null ? '<span class="muted">n/a</span>' : ($v ? '<span class="ok">Atteint</span>' : '<span class="ko">Non atteint</span>');
@endphp
<h1>Tableau de bord mensuel — {{ ucfirst($d['period']['label']) }}</h1>
<div class="muted">Service Système — à transmettre à la DSI avant le 5 du mois suivant — généré le {{ now()->format('d/m/Y H:i') }}</div>
<h2>Synthèse</h2>
<table><tr><th>Tickets reçus</th><th>Incidents</th><th>Demandes</th><th>Résolus</th><th>Clos</th></tr>
<tr><td>{{ $g['received'] }}</td><td>{{ $g['incidents'] }}</td><td>{{ $g['requests'] }}</td><td>{{ $g['resolved'] }}</td><td>{{ $g['closed'] }}</td></tr></table>
<h2>Indicateurs (§9)</h2>
<table><tr><th>Indicateur</th><th>Valeur</th><th>Objectif</th><th>Statut</th></tr>
<tr><td>Respect du délai de prise en compte</td><td>{{ $f($g['ack_rate'], ' %') }}</td><td>≥ {{ $t['ack'] }} %</td><td>{!! $st($c['ack']) !!}</td></tr>
<tr><td>Respect du délai de résolution</td><td>{{ $f($g['resolution_rate'], ' %') }}</td><td>≥ {{ $t['resolution'] }} %</td><td>{!! $st($c['resolution']) !!}</td></tr>
<tr><td>Résolution au premier niveau</td><td>{{ $f($g['n1_rate'], ' %') }}</td><td>≥ {{ $t['n1'] }} %</td><td>{!! $st($c['n1']) !!}</td></tr>
<tr><td>Taux de réouverture</td><td>{{ $f($g['reopen_rate'], ' %') }}</td><td>≤ {{ $t['reopen'] }} %</td><td>{!! $st($c['reopen']) !!}</td></tr>
<tr><td>Stock de tickets en retard</td><td>{{ $g['late_stock'] }} (mois précédent : {{ $g['late_stock_previous'] }})</td><td>En baisse</td><td>{!! $st($c['late_stock']) !!}</td></tr>
<tr><td>Disponibilité des services critiques</td><td>{{ $f($g['availability'], ' %') }}</td><td>≥ {{ $t['availability'] }} %</td><td>{!! $st($c['availability']) !!}</td></tr>
<tr><td>Satisfaction des demandeurs</td><td>{{ $f($g['satisfaction'], ' / 5') }} ({{ $g['surveys'] }} réponses)</td><td>≥ {{ $t['satisfaction'] }}</td><td>{!! $st($c['satisfaction']) !!}</td></tr>
</table>
<h2>Par priorité</h2>
<table><tr><th>Priorité</th><th>Reçus</th><th>Résolus</th><th>Prise en compte</th><th>Résolution</th><th>Délai moyen (hors susp.)</th><th>Objectif 90 %</th></tr>
@foreach($d['by_priority'] as $p)
<tr><td>{{ $p['priority'] === 'demande' ? 'Demandes' : $p['priority'] }}</td><td>{{ $p['received'] }}</td><td>{{ $p['resolved'] }}</td>
<td>{{ $f($p['ack_rate'], ' %') }}</td><td>{{ $f($p['resolution_rate'], ' %') }}</td>
<td>{{ $p['avg_effective_minutes'] === null ? '—' : intdiv((int) $p['avg_effective_minutes'], 60).' h '.str_pad((string) ($p['avg_effective_minutes'] % 60), 2, '0', STR_PAD_LEFT) }}</td>
<td>{!! $st($p['objective_90_met']) !!}</td></tr>
@endforeach
</table>
@if(count($d['availability']))
<h2>Services critiques</h2>
<table><tr><th>Service</th><th>Indisponibilité (min)</th><th>Disponibilité</th></tr>
@foreach($d['availability'] as $a)<tr><td>{{ $a['service'] }}</td><td>{{ $a['downtime_minutes'] }}</td><td>{{ $a['availability'] }} %</td></tr>@endforeach
</table>
@endif
<h2>Répartition par catégorie</h2>
<table><tr><th>Catégorie</th><th>Tickets</th></tr>
@foreach($d['by_category'] as $k => $v)<tr><td>{{ $k }}</td><td>{{ $v }}</td></tr>@endforeach
</table>
</body></html>
