<?php
/**
 * E-Mails über mail() des Webservers (netcup: funktioniert ohne weitere Einrichtung).
 * Ein Fehler beim Versand kommt ins Error-Log und bricht die auslösende Aktion nie ab.
 */

declare(strict_types=1);

/** Absender: MAIL_FROM, sonst noreply@<Domain aus APP_URL>, sonst null (Standard des Servers) */
function mail_absender(): ?string
{
    $host = parse_url((string) env('APP_URL', ''), PHP_URL_HOST);
    $von = env('MAIL_FROM') ?? (is_string($host) ? 'noreply@' . preg_replace('/^www\./i', '', $host) : '');
    return filter_var($von, FILTER_VALIDATE_EMAIL) ? $von : null;
}

/** Text ohne Zeilenumbrüche und Steuerzeichen (Angaben von aussen: keine eigenen Zeilen in Betreff und Text) */
function mail_einzeilig(?string $s): string
{
    return trim((string) preg_replace('/[\p{Z}\p{C}]+/u', ' ', mb_scrub((string) $s, 'UTF-8')));
}

/** Schickt eine Textmail an jede Adresse einzeln. -> true, wenn der Server alle angenommen hat */
function mail_senden(array $an, string $betreff, string $text): bool
{
    $kopf = [
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
        'Auto-Submitted' => 'auto-generated',
    ];
    $von = mail_absender();
    if ($von !== null) {
        $kopf['From'] = mb_encode_mimeheader(mail_einzeilig(env('APP_NAME', 'Riko Menüplan')), 'UTF-8', 'B') . " <{$von}>";
    }
    $betreff = mb_encode_mimeheader(mail_einzeilig($betreff), 'UTF-8', 'B');
    $ok = true;
    foreach ($an as $adresse) {
        try {
            $gesendet = @mail($adresse, $betreff, chunk_split(base64_encode($text)), $kopf, $von !== null ? '-f' . $von : '');
            $grund = $gesendet ? '' : (error_get_last()['message'] ?? 'mail() meldet einen Fehler');
        } catch (Throwable $e) {
            $gesendet = false;
            $grund = $e->getMessage();
        }
        if (!$gesendet) {
            error_log("[riko-menu] E-Mail an {$adresse} nicht gesendet: {$grund}");
            $ok = false;
        }
    }
    return $ok;
}

/** Empfänger für Meldungen an die Admins: ADMIN_EMAIL (mehrere mit Komma), sonst alle aktiven Systemadmins mit E-Mail */
function admin_mail_adressen(): array
{
    $liste = env('ADMIN_EMAIL') !== null
        ? array_map('trim', explode(',', (string) env('ADMIN_EMAIL')))
        : array_column(db_alle("SELECT email FROM users WHERE role = 'admin' AND aktiv = 1 AND email IS NOT NULL ORDER BY id"), 'email');
    return array_values(array_unique(array_filter($liste, static fn($a) => (bool) filter_var($a, FILTER_VALIDATE_EMAIL))));
}
