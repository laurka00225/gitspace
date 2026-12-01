<?php

namespace App\Support;

/**
 * Profils du cahier des charges (§2.1).
 */
final class Roles
{
    public const DEMANDEUR = 'demandeur';
    public const VALIDEUR = 'valideur';
    public const N1 = 'agent_n1';
    public const N2 = 'technicien_n2';
    public const N3 = 'intervenant_n3';
    public const ASTREINTE = 'astreinte';
    public const RESPONSABLE = 'responsable_systeme';
    public const RSSI = 'rssi';
    public const DSI = 'dsi';
    public const ADMIN = 'admin';

    public const LABELS = [
        self::DEMANDEUR => 'Demandeur',
        self::VALIDEUR => 'Valideur',
        self::N1 => 'Agent N1 (support)',
        self::N2 => 'Technicien N2 (administrateur système)',
        self::N3 => 'Intervenant N3 (expert, éditeur, prestataire)',
        self::ASTREINTE => 'Technicien d\'astreinte',
        self::RESPONSABLE => 'Responsable Système',
        self::RSSI => 'RSSI',
        self::DSI => 'DSI / Direction',
        self::ADMIN => 'Administrateur fonctionnel',
    ];

    /** Profils qui traitent des tickets. */
    public const AGENTS = [self::N1, self::N2, self::N3, self::ASTREINTE, self::RESPONSABLE, self::RSSI];
}
