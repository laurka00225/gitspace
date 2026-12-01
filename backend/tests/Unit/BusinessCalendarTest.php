<?php

namespace Tests\Unit;

use App\Services\BusinessCalendar;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/** Décompte en heures ouvrées (EF-30, RG-05, scénario de recette 2). */
class BusinessCalendarTest extends TestCase
{
    private function cal(array $holidays = []): BusinessCalendar
    {
        return new BusinessCalendar('07:30', '17:30', [1, 2, 3, 4, 5], $holidays);
    }

    public function test_scenario_2_vendredi_16h30_plus_2h_ouvrees_donne_lundi_8h30(): void
    {
        $due = $this->cal()->add(Carbon::parse('2026-11-27 16:30'), 120);
        $this->assertSame('2026-11-30 08:30', $due->format('Y-m-d H:i'));
    }

    public function test_jours_feries_respectes(): void
    {
        $due = $this->cal(['2026-12-25'])->add(Carbon::parse('2026-12-24 16:30'), 120);
        $this->assertSame('2026-12-28 08:30', $due->format('Y-m-d H:i'));
    }

    public function test_saisine_hors_plage_demarre_a_l_ouverture(): void
    {
        $this->assertSame('2026-12-01 08:00', $this->cal()->add(Carbon::parse('2026-12-01 06:00'), 30)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-02 08:00', $this->cal()->add(Carbon::parse('2026-12-01 19:00'), 30)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-30 08:00', $this->cal()->add(Carbon::parse('2026-11-28 10:00'), 30)->format('Y-m-d H:i'));
    }

    public function test_jour_ouvre_complet_et_fin_de_journee(): void
    {
        // 1 jour ouvré (600 min) depuis 10 h → lendemain 10 h ; 3 jours depuis jeudi 11 h 30 → mardi 11 h 30
        $this->assertSame('2026-12-02 10:00', $this->cal()->add(Carbon::parse('2026-12-01 10:00'), 600)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-08 11:30', $this->cal()->add(Carbon::parse('2026-12-03 11:30'), 1800)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-01 17:30', $this->cal()->add(Carbon::parse('2026-12-01 16:30'), 60)->format('Y-m-d H:i'));
    }

    public function test_p1_decompte_24h_sur_24(): void
    {
        $due = $this->cal()->add(Carbon::parse('2026-11-28 22:00'), 240, BusinessCalendar::ALWAYS);
        $this->assertSame('2026-11-29 02:00', $due->format('Y-m-d H:i'));
    }

    public function test_minutes_ouvrees_entre_deux_instants(): void
    {
        $c = $this->cal();
        $this->assertSame(120, $c->between(Carbon::parse('2026-11-27 16:30'), Carbon::parse('2026-11-30 08:30')));
        $this->assertSame(0, $c->between(Carbon::parse('2026-11-28 08:00'), Carbon::parse('2026-11-29 18:00')));
        $this->assertSame(600, $c->between(Carbon::parse('2026-12-01 00:00'), Carbon::parse('2026-12-02 00:00')));
        $this->assertSame(300, $c->between(Carbon::parse('2026-12-01 10:00'), Carbon::parse('2026-12-01 15:00'), BusinessCalendar::ALWAYS));
    }

    public function test_add_et_between_sont_coherents(): void
    {
        $c = $this->cal(['2026-12-25']);
        $from = Carbon::parse('2026-12-23 09:17');
        foreach ([1, 59, 600, 1234, 3000] as $m) {
            $this->assertSame($m, $c->between($from, $c->add($from, $m)), "minutes=$m");
        }
    }
}
