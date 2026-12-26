<?php
declare(strict_types=1);

/**
 * Gemeinsame Schnittstelle der Briefdienste (druckt und verschickt das PDF per Post). Jede Organisation nutzt ihr
 * eigenes Konto. Alle Aufrufe gehen über Konnektor::senden() (in Tests über Konnektor::$http ersetzbar).
 *
 * Fehler: EingabeFehler = sicher nichts beauftragt. BriefdienstUnklar = der Auftrag kann angekommen sein und darf
 * nicht ungeprüft wiederholt werden.
 *
 * Optionen: versand (Schlüssel aus versandarten()), farbe (bool), duplex (bool).
 */
interface Briefdienst
{
    public function name(): string;

    /** @return array<string, string> Versandart => Bezeichnung */
    public function versandarten(): array;

    /** Prüft die Zugangsdaten ohne Kosten; gibt eine Meldung für die Einstellungen zurück. */
    public function pruefen(): string;

    /** @return ?array{betrag:float, waehrung:string} null, wenn der Dienst keinen Preis nennt */
    public function preis(int $seiten, array $optionen): ?array;

    /**
     * Beauftragt Druck und Versand. $schluessel kennzeichnet genau diesen Versand beim Dienst.
     * @return array{id:string, status:string}
     */
    public function uebergeben(string $pdf, string $dateiname, array $optionen, string $schluessel): array;

    /** @return array{stufe:string, status:string, sendung:string} stufe: uebergeben, versendet, storniert oder fehler */
    public function status(string $id): array;

    /** @return bool true = storniert, false = nur angefragt (der Status bestätigt es später) */
    public function stornieren(string $id): bool;

    /** Kürzere Wartezeit je Aufruf in Sekunden (Statusabfrage beim Seitenaufruf). */
    public function zeitlimit(int $sekunden): void;

    /** Sucht einen Auftrag zum Schlüssel (nach unklarem Ergebnis); null, wenn nicht gefunden oder nicht möglich. */
    public function finden(string $schluessel): ?string;
}
