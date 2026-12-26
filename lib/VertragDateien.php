<?php
declare(strict_types=1);

/** Dateien zu einem Vertrag (unterschriebene Fassung, Anlagen, Nachträge). Änderbar, solange es den Vertrag gibt. */
final class VertragDateien extends EinkaufDateien
{
    protected const TABELLE = 'kbs_einkauf_vertrag_dateien';
    protected const SPALTE = 'vertrag_id';
    protected const ORDNER = 'vertrag-dateien';

    /** Wie bei allen Vorgängen; im Archiv wird zusätzlich genau die entfernte Datei vermerkt. */
    public function loeschen(int $bezugId, int $id): void
    {
        $sha = null;
        if (in_array($id, array_column($this->liste($bezugId), 'id'), true)) {
            $sha = $this->pruefsumme($id);
        }
        parent::loeschen($bezugId, $id);
        // Hängt derselbe Inhalt noch ein zweites Mal am Vertrag, ist er nicht entfernt
        if ($sha !== null && !in_array($sha, array_map(fn($d) => $this->pruefsumme($d['id']), $this->liste($bezugId)), true)) {
            Archiv::quelleEntferntFallsAktiv($this->pdo, $this->orgId, 'vertrag', $bezugId, $sha, 'Datei beim Vertrag entfernt');
        }
    }

    private function pruefsumme(int $id): ?string
    {
        try {
            return hash('sha256', $this->lesen($id)['inhalt']);
        } catch (EingabeFehler) {
            return null; // fehlt auf der Platte – muss sich trotzdem entfernen lassen
        }
    }

    protected function aenderbarPflicht(int $bezugId): void
    {
        (new Vertraege($this->pdo, $this->orgId))->nachId($bezugId) ?? throw new EingabeFehler('Vertrag nicht gefunden.');
    }
}
