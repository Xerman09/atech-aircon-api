<?php
declare(strict_types=1);

// Single-connection fake SMTP server for SmtpMailer tests.
// Usage: php fake_smtp.php <transcript-file> [reject-auth]
// Prints the listening port on the first line of stdout, serves one session, writes every client line to the transcript.
$transcript = $argv[1] ?? '';
$rejectAuth = ($argv[2] ?? '') === 'reject-auth';

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
echo substr((string) strrchr((string) $name, ':'), 1) . PHP_EOL;
fflush(STDOUT);

$conn = @stream_socket_accept($server, 20);
if ($conn === false) {
    exit(1);
}
$log = [];
$send = static function (string $line) use ($conn): void {
    fwrite($conn, $line . "\r\n");
};
$send('220 fake.smtp.test ESMTP ready');
$inData = false;
$authStep = 0;
while (($line = fgets($conn)) !== false) {
    $log[] = rtrim($line, "\r\n");
    if ($inData) {
        if (rtrim($line, "\r\n") === '.') {
            $inData = false;
            $send('250 2.0.0 queued');
        }
        continue;
    }
    $cmd = strtoupper(rtrim($line, "\r\n"));
    if ($authStep === 1) {
        $authStep = 2;
        $send('334 UGFzc3dvcmQ6');
        continue;
    }
    if ($authStep === 2) {
        $authStep = 0;
        $send($rejectAuth ? '535 5.7.8 Authentication failed' : '235 2.7.0 Authentication successful');
        continue;
    }
    if (str_starts_with($cmd, 'EHLO')) {
        $send('250-fake.smtp.test');
        $send('250-AUTH LOGIN');
        $send('250 8BITMIME');
    } elseif ($cmd === 'AUTH LOGIN') {
        $authStep = 1;
        $send('334 VXNlcm5hbWU6');
    } elseif (str_starts_with($cmd, 'MAIL FROM') || str_starts_with($cmd, 'RCPT TO')) {
        $send('250 OK');
    } elseif ($cmd === 'DATA') {
        $inData = true;
        $send('354 End data with <CR><LF>.<CR><LF>');
    } elseif ($cmd === 'QUIT') {
        $send('221 Bye');
        break;
    } else {
        $send('502 Command not implemented');
    }
}
file_put_contents($transcript, implode("\n", $log));
fclose($conn);
