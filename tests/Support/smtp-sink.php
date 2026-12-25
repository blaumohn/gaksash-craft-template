<?php

/**
 * Testhilfe: kleiner SMTP-Empfänger auf 127.0.0.1 für die Feature-Tests.
 *
 * MAIL_STDOUT schreibt unter PHPUnit nichts, der Test sieht eine Mail daher
 * nur am Empfänger. Aufruf: php smtp-sink.php ORDNER. Die erste Zeile auf
 * stdout ist der Port; jede angenommene Mail landet als Datei
 * ORDNER/<laufende Nummer>.eml (Zeilen To: je Empfänger, dann die Nachricht
 * wie gesendet). Bietet AUTH PLAIN und LOGIN an (die Laufzeit meldet immer an),
 * kein STARTTLS. Läuft, bis der Test den Prozess beendet.
 */

declare(strict_types=1);

$dir = $argv[1] ?? '';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "Ordner fehlt\n");
    exit(2);
}
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "{$error}\n");
    exit(2);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);

$count = 0;
while (($client = @stream_socket_accept($server, -1)) !== false) {
    $count = serve($client, $dir, $count);
    fclose($client);
}

function reply($client, string $line): void
{
    fwrite($client, $line . "\r\n");
}

function serve($client, string $dir, int $count): int
{
    reply($client, '220 sink ESMTP');
    $recipients = [];
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $command = strtoupper(substr($line, 0, 4));
        if ($command === 'EHLO' || $command === 'HELO') {
            fwrite($client, "250-sink\r\n250-AUTH PLAIN LOGIN\r\n250 8BITMIME\r\n");
        } elseif ($command === 'AUTH') {
            authenticate($client, $line);
        } elseif ($command === 'MAIL' || $command === 'RSET') {
            $recipients = [];
            reply($client, '250 OK');
        } elseif ($command === 'RCPT') {
            $recipients[] = trim(substr($line, strpos($line, ':') + 1), ' <>');
            reply($client, '250 OK');
        } elseif ($command === 'DATA') {
            reply($client, '354 go');
            $count++;
            store($client, $dir, $count, $recipients);
            reply($client, '250 OK');
        } elseif ($command === 'QUIT') {
            reply($client, '221 bye');
            break;
        } else {
            reply($client, '250 OK');
        }
    }
    return $count;
}

function authenticate($client, string $line): void
{
    if (stripos($line, 'AUTH LOGIN') === 0 && trim(substr($line, 10)) === '') {
        reply($client, '334 VXNlcm5hbWU6');
        fgets($client);
        reply($client, '334 UGFzc3dvcmQ6');
        fgets($client);
    }
    reply($client, '235 OK');
}

/** @param list<string> $recipients */
function store($client, string $dir, int $count, array $recipients): void
{
    $message = '';
    while (($line = fgets($client)) !== false) {
        if (rtrim($line, "\r\n") === '.') {
            break;
        }
        $message .= $line;
    }
    $head = '';
    foreach ($recipients as $recipient) {
        $head .= "To: {$recipient}\n";
    }
    file_put_contents("{$dir}/{$count}.eml", $head . $message);
}
