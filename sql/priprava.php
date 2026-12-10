<?php
declare(strict_types=1);

/**
 * První spuštění: vytvoří soukromou složku mimo projekt, nový šifrovací klíč a prázdnou databázi.
 * Co už existuje, nechá být. Spuštění z kořene projektu:  php sql/priprava.php
 * Ukázková data potom nahraje:  php sql/seed.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Tento skript jde spustit jen z příkazové řádky.\n");
}

$slozka = require __DIR__ . '/../php/soukroma_slozka.php';
$config = $slozka . '/config.local.php';
$db     = $slozka . '/serialy.db';

if (!is_file($config) && is_file($db)) {
    // Nový klíč by stávající data nedokázal dešifrovat.
    fwrite(STDERR, "Databáze existuje, ale chybí k ní klíč ($config). Doplňte původní soubor s klíčem.\n");
    exit(1);
}
if (!is_dir($slozka) && !mkdir($slozka, 0700, true)) {
    fwrite(STDERR, "Nelze vytvořit složku $slozka.\n");
    exit(1);
}

// Pojistka pro případ, že by složka přece jen ležela pod webem (např. v htdocs).
if (!is_file($slozka . '/.htaccess')) {
    file_put_contents($slozka . '/.htaccess', "Require all denied\n");
}

if (!is_file($config)) {
    $klic = base64_encode(random_bytes(32));
    file_put_contents(
        $config,
        "<?php\n\n// Tajné nastavení. Nepatří do gitu ani do složky webu.\nreturn [\n    'encryption_key' => '$klic',\n];\n"
    );
    echo "Vytvořen šifrovací klíč: $config\n";
}

if (!is_file($db)) {
    $pdo = new PDO('sqlite:' . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string)file_get_contents(__DIR__ . '/schema.sql'));
    echo "Vytvořena databáze: $db\n";
}

echo "Hotovo.\n";
