<?php
declare(strict_types=1);

/** Farb- und Schriftthemen je Organisation. Ausgabe als CSS-Variablen (--kbs-…), Tailwind verweist darauf. */
final class Themen
{
    public const THEMEN = [
        'hanse' => ['name' => 'Hanse', 'beschreibung' => 'Navy und Weinrot – klassisch und seriös, mit Serifen-Überschriften.',
            'primaer' => '#14213d', 'akzent' => '#8c1c22', 'papier' => '#f4f5f7', 'kopf' => 'Fraunces', 'text' => 'Inter'],
        'fjord' => ['name' => 'Fjord', 'beschreibung' => 'Petrol und Bernstein – klar, kühl und freundlich.',
            'primaer' => '#0f3d3e', 'akzent' => '#d9961a', 'papier' => '#f1f5f4', 'kopf' => 'Manrope', 'text' => 'Manrope'],
        'atelier' => ['name' => 'Atelier', 'beschreibung' => 'Aubergine und Himbeere – für Kreative und Agenturen.',
            'primaer' => '#3b1f3f', 'akzent' => '#c23b6a', 'papier' => '#f7f3f6', 'kopf' => 'Lora', 'text' => 'Outfit'],
        'graphit' => ['name' => 'Graphit', 'beschreibung' => 'Schiefer und Kobalt – technisch und nüchtern.',
            'primaer' => '#1f2933', 'akzent' => '#2f5bea', 'papier' => '#f3f4f6', 'kopf' => 'Space Grotesk', 'text' => 'Inter'],
        'wiese' => ['name' => 'Wiese', 'beschreibung' => 'Tannengrün und Olive – naturnah und ruhig.',
            'primaer' => '#1e3a2b', 'akzent' => '#6f8f1f', 'papier' => '#f2f4ee', 'kopf' => 'Plus Jakarta Sans', 'text' => 'Plus Jakarta Sans'],
        'lagune' => ['name' => 'Lagune', 'beschreibung' => 'Ozeanblau und Koralle – frisch, modern und zugänglich.',
            'primaer' => '#0b3c5d', 'akzent' => '#f26b5b', 'papier' => '#f0f6f9', 'kopf' => 'Outfit', 'text' => 'Outfit'],
        'nordlicht' => ['name' => 'Nordlicht', 'beschreibung' => 'Tiefes Indigo und Türkis – digital, wach und zukunftsorientiert.',
            'primaer' => '#1e1b4b', 'akzent' => '#14b8a6', 'papier' => '#f3f4fb', 'kopf' => 'Space Grotesk', 'text' => 'Manrope'],
        'terrakotta' => ['name' => 'Terrakotta', 'beschreibung' => 'Espresso und Terrakotta – warm, handwerklich und edel.',
            'primaer' => '#3b2a24', 'akzent' => '#c2562d', 'papier' => '#f8f3ee', 'kopf' => 'Lora', 'text' => 'Plus Jakarta Sans'],
        'logo' => ['name' => 'Aus dem Logo', 'beschreibung' => 'Primär- und Akzentfarbe werden aus deinem Logo gewonnen.',
            'primaer' => '#334155', 'akzent' => '#0f766e', 'papier' => '#f5f6f7', 'kopf' => 'Inter', 'text' => 'Inter'],
    ];

    public static function istHex(?string $farbe): bool
    {
        return $farbe !== null && preg_match('/^#[0-9a-f]{6}$/i', $farbe) === 1;
    }

    /** Die wirksamen Werte eines Themas (bei „logo“ mit den Farben der Organisation). */
    public static function werte(string $thema, ?string $primaer = null, ?string $akzent = null): array
    {
        $t = self::THEMEN[$thema] ?? self::THEMEN['hanse'];
        if ($thema === 'logo') {
            if (self::istHex($primaer)) {
                $t['primaer'] = strtolower($primaer);
            }
            if (self::istHex($akzent)) {
                $t['akzent'] = strtolower($akzent);
            }
            // Zu helle Logofarben als Primärfarbe abdunkeln, damit weiße Schrift darauf lesbar bleibt.
            $i = 0;
            while (self::kontrast($t['primaer'], '#ffffff') < 4.5 && $i++ < 20) {
                $t['primaer'] = self::mischen($t['primaer'], '#000000', 0.15);
            }
            $t['papier'] = self::mischen($t['primaer'], '#ffffff', 0.955);
        }
        return $t;
    }

    /** Die CSS-Variablen als Liste Name => Wert. */
    public static function variablen(string $thema, ?string $primaer = null, ?string $akzent = null): array
    {
        $t = self::werte($thema, $primaer, $akzent);
        return [
            '--kbs-primaer' => $t['primaer'],
            '--kbs-primaer-text' => self::textFarbe($t['primaer']),
            '--kbs-primaer-tief' => self::mischen($t['primaer'], '#000000', 0.25),
            '--kbs-akzent' => $t['akzent'],
            '--kbs-akzent-text' => self::textFarbe($t['akzent']),
            '--kbs-akzent-hauch' => self::mischen($t['akzent'], '#ffffff', 0.88),
            '--kbs-akzent-lesbar' => self::lesbar($t['akzent'], '#ffffff'),
            '--kbs-papier' => $t['papier'],
            '--kbs-tinte' => self::mischen($t['primaer'], '#000000', 0.1),
            '--kbs-text' => self::mischen($t['primaer'], '#2a2f38', 0.7),
            '--kbs-leise' => self::lesbar(self::mischen($t['primaer'], '#6b7280', 0.75), $t['papier']),
            '--kbs-linie' => self::mischen($t['primaer'], '#ffffff', 0.84),
            '--kbs-font-kopf' => '"' . $t['kopf'] . '", system-ui, sans-serif',
            '--kbs-font-text' => '"' . $t['text'] . '", system-ui, sans-serif',
        ];
    }

    /** CSS-Regel für :root. */
    public static function css(string $thema, ?string $primaer = null, ?string $akzent = null): string
    {
        $zeilen = [];
        foreach (self::variablen($thema, $primaer, $akzent) as $k => $w) {
            $zeilen[] = $k . ':' . $w;
        }
        return ':root{' . implode(';', $zeilen) . '}';
    }

    public static function cssFuerOrg(array $org): string
    {
        return self::css((string)$org['thema'], $org['thema_primaer'] ?? null, $org['thema_akzent'] ?? null);
    }

    // ---------- Farbrechnung ----------

    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    /** Mischt $a mit $b; $anteilB = 0 … 1. */
    public static function mischen(string $a, string $b, float $anteilB): string
    {
        $x = self::rgb($a);
        $y = self::rgb($b);
        $r = [];
        for ($i = 0; $i < 3; $i++) {
            $r[] = (int)round($x[$i] * (1 - $anteilB) + $y[$i] * $anteilB);
        }
        return sprintf('#%02x%02x%02x', ...$r);
    }

    public static function luminanz(string $hex): float
    {
        $l = array_map(function (int $c): float {
            $c /= 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));
        return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
    }

    public static function kontrast(string $a, string $b): float
    {
        $la = self::luminanz($a);
        $lb = self::luminanz($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Weiß oder fast Schwarz – je nachdem, was auf $hintergrund besser lesbar ist. */
    public static function textFarbe(string $hintergrund): string
    {
        return self::kontrast($hintergrund, '#ffffff') >= self::kontrast($hintergrund, '#14161a') ? '#ffffff' : '#14161a';
    }

    /** $farbe so weit abdunkeln, dass sie als Text auf $hintergrund lesbar ist (Kontrast ≥ 4,5). */
    public static function lesbar(string $farbe, string $hintergrund): string
    {
        $i = 0;
        while (self::kontrast($farbe, $hintergrund) < 4.5 && $i++ < 20) {
            $farbe = self::mischen($farbe, '#000000', 0.12);
        }
        return $farbe;
    }
}
