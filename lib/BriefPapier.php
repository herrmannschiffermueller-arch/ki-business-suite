<?php
declare(strict_types=1);

/**
 * Eigenes Briefpapier für Geschäftsbriefe: dieselben Regeln wie bei Rechnungen (RechnungBriefpapier), aber eigene
 * Tabelle kbs_brief_papier und eigener Ordner daten/brief-papier/<Organisation>/.
 */
final class BriefPapier extends RechnungBriefpapier
{
    protected const TABELLE = 'kbs_brief_papier';
    protected const ORDNER = 'brief-papier';

    protected static ?string $basis = null;
}
