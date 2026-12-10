<?php
declare(strict_types=1);

/**
 * Cesta k soukromé složce s databází (serialy.db) a šifrovacím klíčem (config.local.php).
 * Leží vedle složky projektu, takže není v gitu ani ve složce webu. Jiné umístění jde nastavit
 * proměnnou prostředí BVWA2_PRIVATE. Složku vytvoří skript sql/priprava.php.
 */
return getenv('BVWA2_PRIVATE') ?: dirname(__DIR__, 2) . '/BVWA2_private';
