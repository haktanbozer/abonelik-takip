<?php
/** Gelen postaları dosyaya yazan küçük SMTP sunucusu. Kullanım: php sahte-smtp.php KAPI KLASÖR */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$sunucu = stream_socket_server("tcp://127.0.0.1:{$argv[1]}");
for ($sira = 0; ; ) {
    $b = @stream_socket_accept($sunucu, 3600);
    if (!$b) {
        continue;
    }
    fwrite($b, "220 test\r\n");
    while (($satir = fgets($b)) !== false) {
        switch (strtoupper(substr($satir, 0, 4))) {
            case 'EHLO':
                fwrite($b, "250-test\r\n250 AUTH PLAIN\r\n");
                break;
            case 'AUTH':
                fwrite($b, "334 \r\n");
                fgets($b);
                fwrite($b, "235 tamam\r\n");
                break;
            case 'DATA':
                fwrite($b, "354 gonder\r\n");
                $posta = '';
                while (($s = fgets($b)) !== false && $s !== ".\r\n") {
                    $posta .= $s;
                }
                file_put_contents(sprintf('%s/%05d.eml', $argv[2], ++$sira), $posta);
                fwrite($b, "250 tamam\r\n");
                break;
            case 'QUIT':
                fwrite($b, "221 hosca kal\r\n");
                break 2;
            default:
                fwrite($b, "250 tamam\r\n");
        }
    }
    fclose($b);
}
