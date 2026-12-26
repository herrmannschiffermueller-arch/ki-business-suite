<?php
declare(strict_types=1);

/** Führt „ins Archiv“, „anfragen“ oder „verwerfen“ aus und meldet das Ergebnis (ansehen.php und freigabe.php). */
function archivAktion(VertragArchiv $ablage, int $id, string $aktion, string $stand): void
{
    try {
        if ($aktion === 'archivieren') {
            flash($ablage->archivieren($id, $stand) ? 'Der Vertrag liegt jetzt im Archiv.' : 'Der Vertrag liegt bereits unverändert im Archiv.');
        } elseif ($aktion === 'verwerfen') {
            $ablage->verwerfen($id);
            flash('Die Anfrage wurde verworfen. Der Vertrag bleibt unverändert.');
        } elseif ($aktion === 'anfragen') {
            $r = $ablage->anfragen($id);
            if ($r['mailfehler']) {
                flash('Die Anfrage ist gespeichert, aber die E-Mail an die Administratoren ging nicht raus. Bitte sagt selbst Bescheid.', 'fehler');
            } else {
                flash($r['neu'] ? 'Anfrage gesendet. Die Administratoren wurden per E-Mail benachrichtigt.' : 'Zu diesem Vertrag ist nichts Neues anzufragen.');
            }
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
}
