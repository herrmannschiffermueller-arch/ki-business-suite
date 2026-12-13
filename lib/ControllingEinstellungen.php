<?php
declare(strict_types=1);

/** Gemeinsame Einstellungen des Controllings je Organisation: Zuschlag auf Gehälter und Mindestbestand an Liquidität. */
final class ControllingEinstellungen
{
    public const STANDARD = ['zuschlag' => 21, 'mindestbestand' => 0];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** @return array{zuschlag:int, mindestbestand:int} Zuschlag in Prozent, Mindestbestand in Cent */
    public function lesen(): array
    {
        $stmt = $this->pdo->prepare('SELECT zuschlag, mindestbestand FROM kbs_ctl_einstellungen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $z = $stmt->fetch();
        return $z ? ['zuschlag' => (int)$z['zuschlag'], 'mindestbestand' => Geld::ausDb($z['mindestbestand'])] : self::STANDARD;
    }

    public function speichern(array $d): void
    {
        $zuschlag = trim((string)($d['zuschlag'] ?? ''));
        if (!ctype_digit($zuschlag) || (int)$zuschlag > 100) {
            throw new EingabeFehler('Der Zuschlag für Arbeitgeberanteile muss eine ganze Zahl von 0 bis 100 % sein.');
        }
        $mindest = trim((string)($d['mindestbestand'] ?? '')) === '' ? 0 : Geld::parse((string)$d['mindestbestand']);
        if ($mindest < 0 || $mindest > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Mindestbestand darf nicht negativ sein.');
        }
        $this->pdo->prepare('INSERT INTO kbs_ctl_einstellungen (org_id, zuschlag, mindestbestand) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE zuschlag = VALUES(zuschlag), mindestbestand = VALUES(mindestbestand)')
            ->execute([$this->orgId, (int)$zuschlag, Tresor::zu($this->orgId, Geld::fuerDb($mindest))]);
    }
}
