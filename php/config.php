<?php

// Klíč a databáze jsou mimo projekt (viz php/soukroma_slozka.php), tady nesmí být nic tajného.
return (static function (): array {
    $slozka = require __DIR__ . '/soukroma_slozka.php';

    if (!is_file($slozka . '/config.local.php') || !is_file($slozka . '/serialy.db')) {
        error_log('config.php: ve složce ' . $slozka . ' chybí config.local.php nebo serialy.db.');
        if (PHP_SAPI !== 'cli') {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "Aplikace není nastavená. Spusťte v kořeni projektu: php sql/priprava.php\n";
        exit(1);
    }

    return (require $slozka . '/config.local.php') + [
        'db_path'    => $slozka . '/serialy.db',
        'tvmaze_api' => 'https://api.tvmaze.com',   // adresa API pro serial.php (jde přepsat třeba při testování)
    ];
})();
