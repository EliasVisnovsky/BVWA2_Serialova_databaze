<?php
declare(strict_types=1);

/**
 * Migrace existující databáze: doplní plakáty ukázkovým seriálům (podle názvu), které ho ještě nemají.
 * Plakát, který už seriál má (třeba uložený ze serial.php), se nepřepisuje. Ostatní data se nemění.
 *
 * Spuštění z kořene projektu:  php sql/migrace_plakaty.php
 * Skript jde pustit opakovaně.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Tento skript jde spustit jen z příkazové řádky.\n");
}

require __DIR__ . '/../php/db.php';   // $pdo

$upravit = $pdo->prepare("UPDATE serialy SET plakat_url = ? WHERE nazev = ? AND (plakat_url IS NULL OR plakat_url = '')");

$pdo->beginTransaction();
try {
    $celkem = 0;
    foreach (require __DIR__ . '/plakaty.php' as $nazev => $url) {
        $upravit->execute([$url, $nazev]);
        $celkem += $upravit->rowCount();
    }
    $pdo->commit();
    echo "Doplněno plakátů: $celkem.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Migrace selhala, změny byly vráceny: ' . $e->getMessage() . "\n");
    exit(1);
}
