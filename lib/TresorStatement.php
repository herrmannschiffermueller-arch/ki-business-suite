<?php
declare(strict_types=1);

/**
 * PDO-Anweisung, die beim Abholen alle mit Tresor verschlüsselten Werte entschlüsselt.
 * Wird in Db::optionen() als PDO::ATTR_STATEMENT_CLASS gesetzt; der übrige Code liest wie bisher.
 */
class TresorStatement extends PDOStatement
{
    protected function __construct()
    {
    }

    /** Kein Parameter darf wie Geheimtext aussehen, ohne welcher zu sein: Beim Lesen schlüge die ganze Abfrage fehl. */
    public function execute(?array $params = null): bool
    {
        return parent::execute($params === null ? null : array_map(Tresor::entschaerfen(...), $params));
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return Tresor::aufAlles(parent::fetch($mode, $cursorOrientation, $cursorOffset));
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return Tresor::aufAlles(parent::fetchAll($mode, ...$args));
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return Tresor::auf(parent::fetchColumn($column));
    }

    public function getIterator(): Iterator
    {
        while (($zeile = $this->fetch()) !== false) {
            yield $zeile;
        }
    }
}
